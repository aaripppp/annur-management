<?php

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\AttendanceScheduleMode;
use App\Enums\ScheduleExceptionType;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeScheduleResolver;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

/** @param array<string, mixed> $overrides */
function f4ResolverGroup(array $overrides = []): AttendanceGroup
{
    return AttendanceGroup::factory()->create(array_merge([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ], $overrides));
}

function f4ResolverEmployee(): Employee
{
    return Employee::factory()->create(['joined_at' => '2025-01-01']);
}

function f4ResolverAssign(Employee $employee, AttendanceGroup $group, string $from = '2026-01-01', ?string $until = null): EmployeeAttendanceGroupAssignment
{
    return EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => $from,
        'effective_until' => $until,
    ]);
}

function f4ResolverRule(AttendanceGroup $group, string $date, string $type = 'holiday', ?WorkShift $shift = null, ?int $tolerance = null): AttendanceGroupDateRule
{
    return AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => $date,
        'rule_type' => AttendanceGroupDateRuleType::from($type),
        'work_shift_id' => $shift?->id,
        'late_tolerance_minutes' => $tolerance,
        'created_by' => User::factory(),
    ]);
}

function f4ResolverWeeklyGroup(AttendanceGroup $group, WorkShift $shift, int $weekday = 6, bool $working = true): AttendanceGroupWorkSchedule
{
    return AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'weekday' => $weekday,
        'is_working_day' => $working,
        'work_shift_id' => $working ? $shift->id : null,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
}

function f4ResolverIndividual(Employee $employee, WorkShift $shift, int $weekday = 6): EmployeeWorkSchedule
{
    return EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => $weekday,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
}

it('keeps individual exceptions above group date rules', function () {
    $employee = f4ResolverEmployee();
    $group = f4ResolverGroup();
    f4ResolverAssign($employee, $group);
    f4ResolverRule($group, '2026-11-21');
    $exceptionShift = WorkShift::factory()->create(['start_time' => '09:00:00', 'end_time' => '12:00:00']);
    $exception = ScheduleException::factory()->replaceWithShift($exceptionShift)->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-21',
        'exception_type' => ScheduleExceptionType::Replace,
    ]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('replace')
        ->and($resolved['source_id'])->toBe($exception->id);
});

it('gives group date rules priority over individual weekly schedules', function () {
    $employee = f4ResolverEmployee();
    $group = f4ResolverGroup();
    f4ResolverAssign($employee, $group);
    f4ResolverIndividual($employee, WorkShift::factory()->create());
    $rule = f4ResolverRule($group, '2026-11-21');

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('group_date_rule')
        ->and($resolved['source_id'])->toBe($rule->id)
        ->and($resolved['is_working_day'])->toBeFalse();
});

it('keeps individual weekly schedules above group weekly fallback', function () {
    $employee = f4ResolverEmployee();
    $group = f4ResolverGroup();
    $groupShift = WorkShift::factory()->create();
    $individualShift = WorkShift::factory()->create(['start_time' => '09:00:00', 'end_time' => '17:00:00']);
    f4ResolverAssign($employee, $group);
    f4ResolverWeeklyGroup($group, $groupShift);
    $individual = f4ResolverIndividual($employee, $individualShift);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('weekly_schedule')
        ->and($resolved['source_id'])->toBe($individual->id);
});

it('falls back to group weekly schedules when no higher priority source exists', function () {
    $employee = f4ResolverEmployee();
    $group = f4ResolverGroup();
    $shift = WorkShift::factory()->create();
    f4ResolverAssign($employee, $group);
    $schedule = f4ResolverWeeklyGroup($group, $shift);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('group_schedule')
        ->and($resolved['source_id'])->toBe($schedule->id);
});

it('isolates Satpam shift groups and non attendance groups from date rules', function (array $overrides) {
    $employee = f4ResolverEmployee();
    $group = f4ResolverGroup($overrides);
    f4ResolverAssign($employee, $group);
    f4ResolverRule($group, '2026-11-21');

    expect(app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21')['source_type'])->toBe('none');
})->with([
    'Satpam' => [['schedule_mode' => AttendanceScheduleMode::Shift]],
    'non attendance' => [['is_attendance_required' => false]],
]);

it('returns one global rule occurrence for multi unit employees', function () {
    $employee = f4ResolverEmployee();
    $group = f4ResolverGroup();
    f4ResolverAssign($employee, $group);
    f4ResolverRule($group, '2026-11-21');
    EmployeeUnit::factory()->create(['employee_id' => $employee->id, 'school_unit_id' => SchoolUnit::factory(), 'is_primary' => true]);
    EmployeeUnit::factory()->create(['employee_id' => $employee->id, 'school_unit_id' => SchoolUnit::factory(), 'is_primary' => false]);

    $resolved = app(EmployeeScheduleResolver::class)->resolveRange($employee, '2026-11-21', '2026-11-21');

    expect($resolved)->toHaveCount(1)
        ->and($resolved->first()['school_unit_id'])->toBeNull()
        ->and($resolved->first()['attendance_group_id'])->toBe($group->id);
});

it('supports cross day working rules in resolve and timestamp candidates', function () {
    $employee = f4ResolverEmployee();
    $group = f4ResolverGroup();
    $night = WorkShift::factory()->overnight()->create(['school_unit_id' => null, 'start_time' => '23:00:00', 'end_time' => '07:00:00']);
    f4ResolverAssign($employee, $group);
    f4ResolverRule($group, '2026-11-21', 'working', $night, 20);
    $resolver = app(EmployeeScheduleResolver::class);
    $resolved = $resolver->resolve($employee, '2026-11-21');

    expect($resolved['scheduled_end_at']->toDateTimeString())->toBe('2026-11-22 07:00:00')
        ->and($resolved['late_tolerance_minutes'])->toBe(20)
        ->and($resolver->candidatesForTimestamp($employee, '2026-11-22 01:00:00 Asia/Jakarta'))->toHaveCount(1);
});

it('resolves group membership historically as of each work date', function () {
    $employee = f4ResolverEmployee();
    $oldGroup = f4ResolverGroup();
    $newGroup = f4ResolverGroup();
    f4ResolverAssign($employee, $oldGroup, '2026-01-01', '2026-11-22');
    f4ResolverAssign($employee, $newGroup, '2026-11-22');
    f4ResolverRule($oldGroup, '2026-11-21');
    $shift = WorkShift::factory()->create(['school_unit_id' => null]);
    f4ResolverRule($newGroup, '2026-11-23', 'working', $shift);
    $range = app(EmployeeScheduleResolver::class)->resolveRange($employee, '2026-11-21', '2026-11-23');

    expect($range['2026-11-21']['attendance_group_id'])->toBe($oldGroup->id)
        ->and($range['2026-11-23']['attendance_group_id'])->toBe($newGroup->id);
});

it('keeps resolveMany query count bounded as employees grow', function () {
    $group = f4ResolverGroup();
    f4ResolverRule($group, '2026-11-21');

    $queryCount = function (int $count) use ($group): int {
        $employees = Employee::factory()->count($count)->create(['joined_at' => '2025-01-01']);
        foreach ($employees as $employee) {
            f4ResolverAssign($employee, $group);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(EmployeeScheduleResolver::class)->resolveMany($employees->pluck('id'), '2026-11-21');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $oneEmployeeQueries = $queryCount(1);
    $fifteenEmployeeQueries = $queryCount(15);

    expect($oneEmployeeQueries)->toBe($fifteenEmployeeQueries)
        ->and($fifteenEmployeeQueries)->toBeLessThanOrEqual(9);
});

it('remains read only while resolving group date rules', function () {
    $employee = f4ResolverEmployee();
    $group = f4ResolverGroup();
    f4ResolverAssign($employee, $group);
    f4ResolverRule($group, '2026-11-21');
    $before = [AttendanceGroupDateRule::query()->count(), DB::table('attendance_group_date_rules')->max('updated_at')];

    app(EmployeeScheduleResolver::class)->resolveRange($employee, '2026-11-20', '2026-11-23');

    expect([AttendanceGroupDateRule::query()->count(), DB::table('attendance_group_date_rules')->max('updated_at')])->toBe($before);
});
