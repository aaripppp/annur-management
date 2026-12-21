<?php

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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

/** @param array<string, mixed> $overrides */
function g2Employee(array $overrides = []): Employee
{
    return Employee::factory()->create(array_merge(['joined_at' => '2025-01-01'], $overrides));
}

/** @param array<string, mixed> $overrides */
function g2Group(array $overrides = []): AttendanceGroup
{
    return AttendanceGroup::factory()->create(array_merge([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ], $overrides));
}

function g2AssignGroup(Employee $employee, AttendanceGroup $group): EmployeeAttendanceGroupAssignment
{
    return EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);
}

function g2Unit(string $code): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => $code, 'is_active' => true]);
}

function g2AssignUnit(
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
function g2Shift(array $overrides = []): WorkShift
{
    return WorkShift::factory()->create(array_merge([
        'school_unit_id' => null,
        'is_active' => true,
    ], $overrides));
}

/** @return Collection<int, AttendanceGroupWorkSchedule> */
function g2GroupRevision(
    AttendanceGroup $group,
    WorkShift $weekdayShift,
    ?int $schoolUnitId = null,
    string $from = '2026-11-01',
    ?string $until = null,
    ?WorkShift $saturdayShift = null,
    bool $sundayWorking = false,
): Collection {
    $revisionKey = (string) Str::uuid();

    return collect(range(1, 7))->map(function (int $weekday) use ($group, $weekdayShift, $schoolUnitId, $from, $until, $saturdayShift, $sundayWorking, $revisionKey): AttendanceGroupWorkSchedule {
        $isWorkingDay = $weekday <= 6 || $sundayWorking;
        $shift = ! $isWorkingDay
            ? null
            : ($weekday === 6 ? ($saturdayShift ?? $weekdayShift) : $weekdayShift);

        return AttendanceGroupWorkSchedule::factory()->create([
            'attendance_group_id' => $group->id,
            'school_unit_id' => $schoolUnitId,
            'weekday' => $weekday,
            'is_working_day' => $isWorkingDay,
            'work_shift_id' => $shift?->id,
            'late_tolerance_minutes' => $isWorkingDay ? 10 : 0,
            'effective_from' => $from,
            'effective_until' => $until,
            'revision_key' => $revisionKey,
        ]);
    });
}

it('uses the SD group schedule for a teacher whose primary unit is SD', function () {
    $employee = g2Employee();
    $group = g2Group(['name' => 'Guru']);
    $sd = g2Unit('SD');
    $globalShift = g2Shift(['start_time' => '07:00:00', 'end_time' => '15:30:00']);
    $sdShift = g2Shift(['start_time' => '07:00:00', 'end_time' => '14:00:00']);

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, $globalShift);
    $sdRevision = g2GroupRevision($group, $sdShift, $sd->id);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['source_type'])->toBe('group_schedule')
        ->and($resolved['work_shift_id'])->toBe($sdShift->id)
        ->and($resolved['scheduled_start_at']->format('H:i'))->toBe('07:00')
        ->and($resolved['scheduled_end_at']->format('H:i'))->toBe('14:00')
        ->and($resolved['school_unit_id'])->toBe($sd->id)
        ->and($resolved['group_revision_key'])->toBe($sdRevision->first()->revision_key);
});

it('falls back to the global group schedule for a primary SMP unit without a unit rule', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $smp = g2Unit('SMP');
    $globalShift = g2Shift();
    $sdShift = g2Shift(['start_time' => '08:00:00', 'end_time' => '15:00:00']);

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $smp, true);
    g2GroupRevision($group, $globalShift);
    g2GroupRevision($group, $sdShift, $sd->id);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['source_type'])->toBe('group_schedule')
        ->and($resolved['work_shift_id'])->toBe($globalShift->id)
        ->and($resolved['school_unit_id'])->toBeNull();
});

it('falls back to the global group schedule for a primary SMA unit without a unit rule', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sma = g2Unit('SMA');
    $globalShift = g2Shift();

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sma, true);
    g2GroupRevision($group, $globalShift);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['source_type'])->toBe('group_schedule')
        ->and($resolved['work_shift_id'])->toBe($globalShift->id)
        ->and($resolved['school_unit_id'])->toBeNull();
});

it('uses the global group schedule for an employee without any active unit', function () {
    $employee = g2Employee();
    $group = g2Group();
    $globalShift = g2Shift();

    g2AssignGroup($employee, $group);
    g2GroupRevision($group, $globalShift);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['source_type'])->toBe('group_schedule')
        ->and($resolved['work_shift_id'])->toBe($globalShift->id)
        ->and($resolved['school_unit_id'])->toBeNull();
});

it('uses the only active unit as a resolver fallback when it is not primary', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $globalShift = g2Shift();
    $sdShift = g2Shift(['start_time' => '07:00:00', 'end_time' => '14:00:00']);

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, false);
    g2GroupRevision($group, $globalShift);
    g2GroupRevision($group, $sdShift, $sd->id);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['work_shift_id'])->toBe($sdShift->id)
        ->and($resolved['school_unit_id'])->toBe($sd->id);
});

it('uses the primary unit when several units are active', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $smp = g2Unit('SMP');
    $sdShift = g2Shift(['start_time' => '07:00:00', 'end_time' => '14:00:00']);
    $smpShift = g2Shift(['start_time' => '07:30:00', 'end_time' => '15:00:00']);

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, false);
    g2AssignUnit($employee, $smp, true);
    g2GroupRevision($group, $sdShift, $sd->id);
    g2GroupRevision($group, $smpShift, $smp->id);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['work_shift_id'])->toBe($smpShift->id)
        ->and($resolved['school_unit_id'])->toBe($smp->id);
});

it('resolves the primary unit change as of the work date with half open boundaries', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $smp = g2Unit('SMP');
    $sdShift = g2Shift(['start_time' => '07:00:00', 'end_time' => '14:00:00']);
    $smpShift = g2Shift(['start_time' => '07:30:00', 'end_time' => '15:00:00']);

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true, '2026-11-01', '2026-11-20');
    g2AssignUnit($employee, $smp, true, '2026-11-20');
    g2GroupRevision($group, $sdShift, $sd->id);
    g2GroupRevision($group, $smpShift, $smp->id);

    $resolver = app(EmployeeScheduleResolver::class);
    $before = $resolver->resolve($employee, '2026-11-19');
    $onBoundary = $resolver->resolve($employee, '2026-11-20');
    $range = $resolver->resolveRange($employee, '2026-11-19', '2026-11-20');

    expect($before['school_unit_id'])->toBe($sd->id)
        ->and($before['work_shift_id'])->toBe($sdShift->id)
        ->and($onBoundary['school_unit_id'])->toBe($smp->id)
        ->and($onBoundary['work_shift_id'])->toBe($smpShift->id)
        ->and($range->get('2026-11-19')['school_unit_id'])->toBe($sd->id)
        ->and($range->get('2026-11-20')['school_unit_id'])->toBe($smp->id);
});

it('throws an explicit conflict when several active units have no primary', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $smp = g2Unit('SMP');

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd);
    g2AssignUnit($employee, $smp);
    g2GroupRevision($group, g2Shift());

    expect(fn () => app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18'))
        ->toThrow(InvalidArgumentException::class, 'ambigu tanpa Unit Utama');
});

it('throws an explicit conflict when more than one active unit is primary', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $smp = g2Unit('SMP');

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2AssignUnit($employee, $smp, true);
    g2GroupRevision($group, g2Shift());

    expect(fn () => app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18'))
        ->toThrow(InvalidArgumentException::class, 'lebih dari satu Unit Utama');
});

it('does not fall back to global when the unit schedule explicitly marks the day off', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $globalShift = g2Shift();
    $sdShift = g2Shift(['start_time' => '07:00:00', 'end_time' => '14:00:00']);

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, $globalShift, null, '2026-11-01', null, null, true);
    $sdRevision = g2GroupRevision($group, $sdShift, $sd->id);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-22');

    expect($resolved['source_type'])->toBe('group_schedule')
        ->and($resolved['is_working_day'])->toBeFalse()
        ->and($resolved['work_shift_id'])->toBeNull()
        ->and($resolved['school_unit_id'])->toBe($sd->id)
        ->and($resolved['source_id'])->toBe($sdRevision->firstWhere('weekday', 7)->id);
});

it('keeps future unit revisions out of earlier work dates', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $oldShift = g2Shift(['start_time' => '07:00:00', 'end_time' => '14:00:00']);
    $newShift = g2Shift(['start_time' => '08:00:00', 'end_time' => '15:00:00']);

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, g2Shift());
    g2GroupRevision($group, $oldShift, $sd->id, '2026-11-01', '2026-12-01');
    g2GroupRevision($group, $newShift, $sd->id, '2026-12-01');

    $resolver = app(EmployeeScheduleResolver::class);
    $before = $resolver->resolve($employee, '2026-11-30');
    $after = $resolver->resolve($employee, '2026-12-01');

    expect($before['work_shift_id'])->toBe($oldShift->id)
        ->and($before['school_unit_id'])->toBe($sd->id)
        ->and($after['work_shift_id'])->toBe($newShift->id)
        ->and($after['school_unit_id'])->toBe($sd->id);
});

it('keeps a distinct Saturday shift from the unit weekday shift', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $weekday = g2Shift(['start_time' => '07:00:00', 'end_time' => '14:00:00']);
    $saturday = g2Shift(['start_time' => '08:00:00', 'end_time' => '12:00:00']);

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, g2Shift(), null, '2026-11-01', null, g2Shift(['start_time' => '09:00:00', 'end_time' => '11:00:00']));
    g2GroupRevision($group, $weekday, $sd->id, '2026-11-01', null, $saturday);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21');

    expect($resolved['work_shift_id'])->toBe($saturday->id)
        ->and($resolved['scheduled_start_at']->format('H:i'))->toBe('08:00')
        ->and($resolved['scheduled_end_at']->format('H:i'))->toBe('12:00')
        ->and($resolved['school_unit_id'])->toBe($sd->id);
});

it('keeps Sunday off when the selected unit has an explicit Sunday holiday', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, g2Shift(), null, '2026-11-01', null, null, true);
    g2GroupRevision($group, g2Shift(), $sd->id);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-22');

    expect($resolved['source_type'])->toBe('group_schedule')
        ->and($resolved['is_working_day'])->toBeFalse()
        ->and($resolved['school_unit_id'])->toBe($sd->id);
});

it('keeps an overnight unit group shift safe across midnight', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $night = g2Shift(['start_time' => '23:00:00', 'end_time' => '07:00:00', 'ends_next_day' => true]);

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, g2Shift());
    g2GroupRevision($group, $night, $sd->id);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['work_shift_id'])->toBe($night->id)
        ->and($resolved['scheduled_start_at']->toDateTimeString())->toBe('2026-11-18 23:00:00')
        ->and($resolved['scheduled_end_at']->toDateTimeString())->toBe('2026-11-19 07:00:00')
        ->and($resolved['school_unit_id'])->toBe($sd->id);
});

it('keeps an individual exception above the selected unit group schedule', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, g2Shift(), $sd->id);
    $exception = ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-18',
        'exception_type' => ScheduleExceptionType::DayOff,
    ]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['source_type'])->toBe('day_off')
        ->and($resolved['source_id'])->toBe($exception->id)
        ->and($resolved['is_working_day'])->toBeFalse();
});

it('keeps a group date rule above the selected unit group schedule', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, g2Shift(), $sd->id);
    $dateRule = AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-18',
    ]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['source_type'])->toBe('group_date_rule')
        ->and($resolved['source_id'])->toBe($dateRule->id)
        ->and($resolved['is_working_day'])->toBeFalse();
});

it('keeps an individual weekly schedule above the selected unit group schedule', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');
    $individualShift = g2Shift(['start_time' => '09:00:00', 'end_time' => '17:00:00']);

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, g2Shift(), $sd->id);
    $individual = EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 3,
        'is_working_day' => true,
        'work_shift_id' => $individualShift->id,
        'effective_from' => '2026-11-01',
        'revision_key' => (string) Str::uuid(),
    ]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['source_type'])->toBe('weekly_schedule')
        ->and($resolved['source_id'])->toBe($individual->id)
        ->and($resolved['work_shift_id'])->toBe($individualShift->id);
});

it('reports the effective unit group schedule as the group_schedule source', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, g2Shift());
    $sdRevision = g2GroupRevision($group, g2Shift(), $sd->id);
    $source = $sdRevision->firstWhere('weekday', 3);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['source_type'])->toBe('group_schedule')
        ->and($resolved['source_id'])->toBe($source->id)
        ->and($resolved['attendance_group_id'])->toBe($group->id)
        ->and($resolved['group_revision_key'])->toBe($source->revision_key)
        ->and($resolved['school_unit_id'])->toBe($sd->id);
});

it('keeps resolve many query count constant as employee count grows', function () {
    $group = g2Group();
    $sd = g2Unit('SD');
    g2GroupRevision($group, g2Shift());
    g2GroupRevision($group, g2Shift(), $sd->id);

    $countQueries = function (int $count) use ($group, $sd): int {
        $employees = Employee::factory()->count($count)->create(['joined_at' => '2025-01-01']);

        foreach ($employees as $employee) {
            g2AssignGroup($employee, $group);
            g2AssignUnit($employee, $sd, true);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(EmployeeScheduleResolver::class)->resolveMany($employees->pluck('id'), '2026-11-18');
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queryCount;
    };

    expect($countQueries(1))->toBe($countQueries(20))
        ->and($countQueries(1))->toBeLessThanOrEqual(9);
});

it('keeps resolve range query count constant as the date range grows', function () {
    $employee = g2Employee();
    $group = g2Group();
    $sd = g2Unit('SD');

    g2AssignGroup($employee, $group);
    g2AssignUnit($employee, $sd, true);
    g2GroupRevision($group, g2Shift());
    g2GroupRevision($group, g2Shift(), $sd->id);

    $countQueries = function (string $endDate) use ($employee): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(EmployeeScheduleResolver::class)->resolveRange($employee, '2026-11-01', $endDate);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queryCount;
    };

    expect($countQueries('2026-11-07'))->toBe($countQueries('2026-11-30'))
        ->and($countQueries('2026-11-30'))->toBeLessThanOrEqual(10);
});
