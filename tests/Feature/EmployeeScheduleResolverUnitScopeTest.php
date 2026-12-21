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
use App\Models\WorkShift;
use App\Services\EmployeeScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function g43Resolver(): EmployeeScheduleResolver
{
    return app(EmployeeScheduleResolver::class);
}

function g43Employee(): Employee
{
    return Employee::factory()->create(['joined_at' => '2025-01-01']);
}

function g43Group(): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

function g43AssignGroup(Employee $employee, AttendanceGroup $group, string $from = '2026-01-01', ?string $until = null): EmployeeAttendanceGroupAssignment
{
    return EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => $from,
        'effective_until' => $until,
    ]);
}

function g43Unit(string $code): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => $code, 'is_active' => true]);
}

function g43AssignUnit(
    Employee $employee,
    SchoolUnit $unit,
    bool $isPrimary = false,
    string $from = '2026-11-01',
    ?string $until = null,
): EmployeeUnit {
    return EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'is_primary' => $isPrimary,
        'effective_from' => $from,
        'effective_until' => $until,
    ]);
}

/** @param array<string, mixed> $overrides */
function g43Shift(array $overrides = []): WorkShift
{
    return WorkShift::factory()->create(array_merge([
        'school_unit_id' => null,
        'is_active' => true,
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ], $overrides));
}

function g43Rule(
    AttendanceGroup $group,
    string $date,
    ?SchoolUnit $unit = null,
    string $type = 'holiday',
    ?WorkShift $shift = null,
): AttendanceGroupDateRule {
    return AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'school_unit_id' => $unit?->id,
        'work_date' => $date,
        'rule_type' => AttendanceGroupDateRuleType::from($type),
        'work_shift_id' => $shift?->id,
    ]);
}

function g43Weekly(AttendanceGroup $group, WorkShift $shift, ?int $schoolUnitId = null, string $date = '2026-11-21'): AttendanceGroupWorkSchedule
{
    return AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'school_unit_id' => $schoolUnitId,
        'weekday' => CarbonImmutable::parse($date)->dayOfWeekIso,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-11-01',
    ]);
}

function g43Individual(Employee $employee, WorkShift $shift, string $date = '2026-11-21'): EmployeeWorkSchedule
{
    return EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => CarbonImmutable::parse($date)->dayOfWeekIso,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-11-01',
    ]);
}

/** @return array<string,array<string,mixed>> */
function g43NormalizedRange(Collection $range): array
{
    return $range->map(fn (array $result): array => [
        ...$result,
        'scheduled_start_at' => $result['scheduled_start_at']?->toIso8601String(),
        'scheduled_end_at' => $result['scheduled_end_at']?->toIso8601String(),
    ])->all();
}

it('uses the unit date rule instead of the global date rule for the same date', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $globalShift = g43Shift(['start_time' => '07:00:00', 'end_time' => '15:00:00']);
    $sdShift = g43Shift(['start_time' => '08:00:00', 'end_time' => '14:00:00']);

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    g43Rule($group, '2026-11-21', null, 'working', $globalShift);
    $sdRule = g43Rule($group, '2026-11-21', $sd, 'working', $sdShift);

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('group_date_rule')
        ->and($resolved['source_id'])->toBe($sdRule->id)
        ->and($resolved['school_unit_id'])->toBe($sd->id)
        ->and($resolved['work_shift_id'])->toBe($sdShift->id)
        ->and($resolved['scheduled_start_at']->format('H:i'))->toBe('08:00');
});

it('uses a unit holiday over a global working rule', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $globalShift = g43Shift();

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    g43Rule($group, '2026-11-21', null, 'working', $globalShift);
    $sdRule = g43Rule($group, '2026-11-21', $sd, 'holiday');

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('group_date_rule')
        ->and($resolved['source_id'])->toBe($sdRule->id)
        ->and($resolved['school_unit_id'])->toBe($sd->id)
        ->and($resolved['is_working_day'])->toBeFalse()
        ->and($resolved['work_shift_id'])->toBeNull()
        ->and($resolved['scheduled_start_at'])->toBeNull()
        ->and($resolved['scheduled_end_at'])->toBeNull();
});

it('uses a unit working rule over a global holiday', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $shift = g43Shift(['start_time' => '08:00:00', 'end_time' => '14:00:00']);

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    g43Rule($group, '2026-11-21', null, 'holiday');
    $sdRule = g43Rule($group, '2026-11-21', $sd, 'working', $shift);

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_id'])->toBe($sdRule->id)
        ->and($resolved['school_unit_id'])->toBe($sd->id)
        ->and($resolved['is_working_day'])->toBeTrue()
        ->and($resolved['work_shift_id'])->toBe($shift->id);
});

it('falls back to the global date rule when the selected unit has no rule', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    $globalRule = g43Rule($group, '2026-11-21');

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('group_date_rule')
        ->and($resolved['source_id'])->toBe($globalRule->id)
        ->and($resolved['school_unit_id'])->toBeNull();
});

it('falls back to the weekly schedule when no active date rule exists', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $shift = g43Shift();

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    $voided = g43Rule($group, '2026-11-21');
    $voided->update(['voided_at' => now()]);
    $weekly = g43Weekly($group, $shift);

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('group_schedule')
        ->and($resolved['source_id'])->toBe($weekly->id)
        ->and($resolved['school_unit_id'])->toBeNull();
});

it('uses the global date rule for an employee without any unit assignment', function () {
    $employee = g43Employee();
    $group = g43Group();

    g43AssignGroup($employee, $group);
    $globalRule = g43Rule($group, '2026-11-21');

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_id'])->toBe($globalRule->id)
        ->and($resolved['school_unit_id'])->toBeNull();
});

it('uses the rule of the only active unit even when it is not primary', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $shift = g43Shift();

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, false);
    $sdRule = g43Rule($group, '2026-11-21', $sd, 'working', $shift);

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_id'])->toBe($sdRule->id)
        ->and($resolved['school_unit_id'])->toBe($sd->id);
});

it('uses the primary unit rule and ignores additional non primary units', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $smp = g43Unit('SMP');
    $tk = g43Unit('TK');
    $sdShift = g43Shift(['start_time' => '07:00:00', 'end_time' => '14:00:00']);
    $smpShift = g43Shift(['start_time' => '07:30:00', 'end_time' => '15:00:00']);
    $tkShift = g43Shift(['start_time' => '08:00:00', 'end_time' => '15:30:00']);

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, false);
    g43AssignUnit($employee, $smp, true);
    g43AssignUnit($employee, $tk, false);
    g43Rule($group, '2026-11-21', $sd, 'working', $sdShift);
    $smpRule = g43Rule($group, '2026-11-21', $smp, 'working', $smpShift);
    g43Rule($group, '2026-11-21', $tk, 'working', $tkShift);

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_id'])->toBe($smpRule->id)
        ->and($resolved['school_unit_id'])->toBe($smp->id)
        ->and($resolved['work_shift_id'])->toBe($smpShift->id);
});

it('follows the G.2 error policy when a date rule exists but units are ambiguous', function (bool $twoPrimaries, string $message) {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $smp = g43Unit('SMP');

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, $twoPrimaries);
    g43AssignUnit($employee, $smp, $twoPrimaries);
    g43Rule($group, '2026-11-21');

    expect(fn () => g43Resolver()->resolve($employee, '2026-11-21'))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'no primary' => [false, 'ambigu tanpa Unit Utama'],
    'two primaries' => [true, 'lebih dari satu Unit Utama'],
]);

it('lets an individual exception win without forcing unit selection', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $smp = g43Unit('SMP');

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, false);
    g43AssignUnit($employee, $smp, false);
    g43Rule($group, '2026-11-21');
    $exception = ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-21',
        'exception_type' => ScheduleExceptionType::DayOff,
    ]);

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('day_off')
        ->and($resolved['source_id'])->toBe($exception->id)
        ->and($resolved['is_working_day'])->toBeFalse();
});

it('keeps an individual weekly schedule above the group weekly fallback', function () {
    $employee = g43Employee();
    $group = g43Group();
    $groupShift = g43Shift();
    $individualShift = g43Shift(['start_time' => '09:00:00', 'end_time' => '17:00:00']);

    g43AssignGroup($employee, $group);
    g43Weekly($group, $groupShift);
    $individual = g43Individual($employee, $individualShift);

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('weekly_schedule')
        ->and($resolved['source_id'])->toBe($individual->id)
        ->and($resolved['work_shift_id'])->toBe($individualShift->id);
});

it('keeps a scoped date rule above an individual weekly schedule', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $individualShift = g43Shift(['start_time' => '09:00:00', 'end_time' => '17:00:00']);

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    g43Individual($employee, $individualShift);
    $sdRule = g43Rule($group, '2026-11-21', $sd, 'holiday');

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('group_date_rule')
        ->and($resolved['source_id'])->toBe($sdRule->id);
});

it('uses the primary unit as of each date when the primary changes mid month', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $smp = g43Unit('SMP');
    $sdShift = g43Shift(['start_time' => '07:00:00', 'end_time' => '14:00:00']);
    $smpShift = g43Shift(['start_time' => '07:30:00', 'end_time' => '15:00:00']);

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true, '2026-11-01', '2026-11-20');
    g43AssignUnit($employee, $smp, true, '2026-11-20');
    $sdRule = g43Rule($group, '2026-11-10', $sd, 'working', $sdShift);
    $smpRule = g43Rule($group, '2026-11-20', $smp, 'working', $smpShift);

    $range = g43Resolver()->resolveRange($employee, '2026-11-01', '2026-11-30');

    expect($range['2026-11-10']['source_id'])->toBe($sdRule->id)
        ->and($range['2026-11-10']['school_unit_id'])->toBe($sd->id)
        ->and($range['2026-11-20']['source_id'])->toBe($smpRule->id)
        ->and($range['2026-11-20']['school_unit_id'])->toBe($smp->id);
});

it('stops using an ended unit assignment on later dates', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true, '2026-11-01', '2026-11-20');
    $sdRule = g43Rule($group, '2026-11-19', $sd, 'holiday');
    $globalRule = g43Rule($group, '2026-11-21');

    $resolver = g43Resolver();

    expect($resolver->resolve($employee, '2026-11-19')['source_id'])->toBe($sdRule->id)
        ->and($resolver->resolve($employee, '2026-11-19')['school_unit_id'])->toBe($sd->id)
        ->and($resolver->resolve($employee, '2026-11-21')['source_id'])->toBe($globalRule->id)
        ->and($resolver->resolve($employee, '2026-11-21')['school_unit_id'])->toBeNull();
});

it('uses a global shift stored on a unit working rule', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $globalShift = g43Shift();

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    $sdRule = g43Rule($group, '2026-11-21', $sd, 'working', $globalShift);

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_id'])->toBe($sdRule->id)
        ->and($resolved['work_shift_id'])->toBe($globalShift->id)
        ->and($resolved['school_unit_id'])->toBe($sd->id);
});

it('uses an own unit shift stored on a unit working rule', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $unitShift = g43Shift(['school_unit_id' => $sd->id, 'start_time' => '08:00:00', 'end_time' => '13:00:00']);

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    $sdRule = g43Rule($group, '2026-11-21', $sd, 'working', $unitShift);

    $resolved = g43Resolver()->resolve($employee, '2026-11-21');

    expect($resolved['source_id'])->toBe($sdRule->id)
        ->and($resolved['work_shift_id'])->toBe($unitShift->id)
        ->and($resolved['school_unit_id'])->toBe($sd->id);
});

it('keeps an overnight unit date rule on the original work date', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $night = g43Shift(['start_time' => '22:00:00', 'end_time' => '07:00:00', 'ends_next_day' => true]);

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    g43Rule($group, '2026-11-21', $sd, 'working', $night);
    $resolver = g43Resolver();

    $resolved = $resolver->resolve($employee, '2026-11-21');
    $candidates = $resolver->candidatesForTimestamp($employee, '2026-11-22 01:00:00 Asia/Jakarta');

    expect($resolved['work_date'])->toBe('2026-11-21')
        ->and($resolved['scheduled_start_at']->toDateTimeString())->toBe('2026-11-21 22:00:00')
        ->and($resolved['scheduled_end_at']->toDateTimeString())->toBe('2026-11-22 07:00:00')
        ->and($resolved['school_unit_id'])->toBe($sd->id)
        ->and($candidates)->toHaveCount(1)
        ->and($candidates->first()['work_date'])->toBe('2026-11-21');
});

it('reports group_date_rule source with the selected scope metadata', function () {
    $group = g43Group();
    $sd = g43Unit('SD');
    $unitEmployee = g43Employee();
    $globalEmployee = g43Employee();

    g43AssignGroup($unitEmployee, $group);
    g43AssignGroup($globalEmployee, $group);
    g43AssignUnit($unitEmployee, $sd, true);
    g43Rule($group, '2026-11-21');
    g43Rule($group, '2026-11-21', $sd, 'working', g43Shift());

    $results = g43Resolver()->resolveMany([$unitEmployee->id, $globalEmployee->id], '2026-11-21');

    expect($results[$unitEmployee->id]['source_type'])->toBe('group_date_rule')
        ->and($results[$unitEmployee->id]['school_unit_id'])->toBe($sd->id)
        ->and($results[$globalEmployee->id]['source_type'])->toBe('group_date_rule')
        ->and($results[$globalEmployee->id]['school_unit_id'])->toBeNull();
});

it('produces only one occurrence when global and unit rules overlap', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    $globalRule = g43Rule($group, '2026-11-21', null, 'working', g43Shift(['start_time' => '07:00:00']));
    $sdRule = g43Rule($group, '2026-11-21', $sd, 'working', g43Shift(['start_time' => '08:00:00']));
    $resolver = g43Resolver();

    $range = $resolver->resolveRange($employee, '2026-11-21', '2026-11-21');
    $candidates = $resolver->candidatesForTimestamp($employee, '2026-11-21 10:00:00 Asia/Jakarta');

    expect($globalRule->id)->not->toBe($sdRule->id)
        ->and($range)->toHaveCount(1)
        ->and($range->first()['source_id'])->toBe($sdRule->id)
        ->and($candidates)->toHaveCount(1)
        ->and($candidates->first()['source_id'])->toBe($sdRule->id);
});

it('keeps resolveMany query count bounded as employee count grows', function () {
    $group = g43Group();
    $sd = g43Unit('SD');
    $shift = g43Shift();

    g43Weekly($group, $shift);
    g43Rule($group, '2026-11-21');

    $countQueries = function (int $count) use ($group, $sd): int {
        $employees = Employee::factory()->count($count)->create(['joined_at' => '2025-01-01']);

        foreach ($employees->values() as $index => $employee) {
            g43AssignGroup($employee, $group);

            if ($index === 0) {
                g43AssignUnit($employee, $sd, true);
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        g43Resolver()->resolveMany($employees->pluck('id'), '2026-11-21');
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queryCount;
    };

    $oneEmployeeQueries = $countQueries(1);
    $fifteenEmployeeQueries = $countQueries(15);

    expect($oneEmployeeQueries)->toBe($fifteenEmployeeQueries)
        ->and($fifteenEmployeeQueries)->toBeLessThanOrEqual(9);
});

it('keeps resolveRange query count bounded for a month of scoped rules', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');
    $shift = g43Shift();

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    g43Weekly($group, $shift);
    g43Rule($group, '2026-11-21');
    g43Rule($group, '2026-11-21', $sd);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $results = g43Resolver()->resolveRange($employee, '2026-11-01', '2026-11-30');
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($results)->toHaveCount(30)
        ->and($queryCount)->toBeLessThanOrEqual(9);
});

it('does not mutate date rules while resolving scoped schedules', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, true);
    g43Rule($group, '2026-11-21');
    g43Rule($group, '2026-11-21', $sd, 'holiday');

    $before = [
        AttendanceGroupDateRule::query()->count(),
        DB::table('attendance_group_date_rules')->max('updated_at'),
    ];

    g43Resolver()->resolveMany([$employee->id], '2026-11-21');
    g43Resolver()->resolveRange($employee, '2026-11-20', '2026-11-22');

    expect([
        AttendanceGroupDateRule::query()->count(),
        DB::table('attendance_group_date_rules')->max('updated_at'),
    ])->toBe($before);
});

it('keeps legacy global rules unchanged for employees with units', function () {
    $employee = g43Employee();
    $group = g43Group();
    $sd = g43Unit('SD');

    g43AssignGroup($employee, $group);
    g43AssignUnit($employee, $sd, false);
    $legacyRule = g43Rule($group, '2026-11-21');

    $resolver = g43Resolver();
    $single = $resolver->resolve($employee, '2026-11-21');
    $many = $resolver->resolveMany([$employee->id], '2026-11-21')->get($employee->id);
    $range = $resolver->resolveRange($employee, '2026-11-21', '2026-11-21')->get('2026-11-21');

    expect($legacyRule->school_unit_id)->toBeNull()
        ->and($single['source_type'])->toBe('group_date_rule')
        ->and($single['school_unit_id'])->toBeNull()
        ->and($many['source_id'])->toBe($legacyRule->id)
        ->and($range['source_id'])->toBe($legacyRule->id);
});

it('keeps batch ranges identical across unit and group effective boundaries', function () {
    $sd = g43Unit('SD-BATCH');
    $smp = g43Unit('SMP-BATCH');
    $oldGroup = g43Group();
    $newGroup = g43Group();
    $unitEmployee = g43Employee();
    $globalEmployee = g43Employee();
    $oldShift = g43Shift(['start_time' => '07:00:00', 'end_time' => '14:00:00']);
    $newShift = g43Shift(['start_time' => '08:00:00', 'end_time' => '15:00:00']);

    g43AssignGroup($unitEmployee, $oldGroup, '2026-01-01', '2026-11-20');
    g43AssignGroup($unitEmployee, $newGroup, '2026-11-20');
    g43AssignGroup($globalEmployee, $oldGroup);
    g43AssignUnit($unitEmployee, $sd, true, '2026-01-01', '2026-11-20');
    g43AssignUnit($unitEmployee, $smp, true, '2026-11-20');
    g43Weekly($oldGroup, $oldShift, null, '2026-11-18');
    g43Weekly($newGroup, $newShift, null, '2026-11-21');
    $sdRule = g43Rule($oldGroup, '2026-11-19', $sd, 'working', $oldShift);
    $smpRule = g43Rule($newGroup, '2026-11-21', $smp, 'working', $newShift);
    $globalRule = g43Rule($oldGroup, '2026-11-21');
    $employees = collect([$unitEmployee, $globalEmployee]);
    $resolver = g43Resolver();
    $legacy = $employees->mapWithKeys(fn (Employee $employee): array => [
        $employee->id => g43NormalizedRange(
            $resolver->resolveRange($employee, '2026-11-18', '2026-11-23'),
        ),
    ]);
    $batch = $resolver->resolveRangeForEmployees(
        $employees->pluck('id'),
        '2026-11-18',
        '2026-11-23',
    )->map(fn (Collection $range): array => g43NormalizedRange($range));

    expect($batch->all())->toBe($legacy->all())
        ->and($batch[$unitEmployee->id]['2026-11-19']['source_id'])->toBe($sdRule->id)
        ->and($batch[$unitEmployee->id]['2026-11-19']['school_unit_id'])->toBe($sd->id)
        ->and($batch[$unitEmployee->id]['2026-11-21']['source_id'])->toBe($smpRule->id)
        ->and($batch[$unitEmployee->id]['2026-11-21']['school_unit_id'])->toBe($smp->id)
        ->and($batch[$globalEmployee->id]['2026-11-21']['source_id'])->toBe($globalRule->id)
        ->and($batch[$globalEmployee->id]['2026-11-21']['school_unit_id'])->toBeNull();
});
