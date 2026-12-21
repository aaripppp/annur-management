<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\ScheduleExceptionType;
use App\Livewire\EmployeeWorkScheduleManagement;
use App\Models\AttendanceGroup;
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
use App\Services\ScheduleExceptionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

/** @param array<string, mixed> $overrides */
function f3Group(array $overrides = []): AttendanceGroup
{
    return AttendanceGroup::factory()->create(array_merge([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ], $overrides));
}

/** @param array<string, mixed> $overrides */
function f3Employee(array $overrides = []): Employee
{
    return Employee::factory()->create(array_merge(['joined_at' => '2025-01-01'], $overrides));
}

function f3AssignGroup(Employee $employee, AttendanceGroup $group, string $from = '2026-01-01', ?string $until = null): EmployeeAttendanceGroupAssignment
{
    return EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => $from,
        'effective_until' => $until,
    ]);
}

/** @return Collection<int, AttendanceGroupWorkSchedule> */
function f3GroupRevision(
    AttendanceGroup $group,
    WorkShift $weekdayShift,
    string $from = '2026-11-01',
    ?string $until = null,
    ?WorkShift $saturdayShift = null,
): Collection {
    $revisionKey = (string) Str::uuid();

    return collect(range(1, 7))->map(fn (int $weekday): AttendanceGroupWorkSchedule => AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'weekday' => $weekday,
        'is_working_day' => $weekday <= 6,
        'work_shift_id' => $weekday <= 5 ? $weekdayShift->id : ($weekday === 6 ? ($saturdayShift ?? $weekdayShift)->id : null),
        'late_tolerance_minutes' => $weekday <= 6 ? 10 : 0,
        'effective_from' => $from,
        'effective_until' => $until,
        'revision_key' => $revisionKey,
    ]));
}

function f3IndividualSchedule(Employee $employee, WorkShift $shift, int $weekday, bool $working = true): EmployeeWorkSchedule
{
    return EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => $weekday,
        'is_working_day' => $working,
        'work_shift_id' => $working ? $shift->id : null,
        'effective_from' => '2026-11-01',
        'revision_key' => (string) Str::uuid(),
    ]);
}

it('falls back to the regular group schedule for weekdays Saturday and Sunday', function () {
    $employee = f3Employee();
    $group = f3Group(['name' => 'Guru']);
    $weekday = WorkShift::factory()->create(['start_time' => '07:00:00', 'end_time' => '15:30:00']);
    $saturday = WorkShift::factory()->create(['start_time' => '08:00:00', 'end_time' => '12:00:00']);
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, $weekday, saturdayShift: $saturday);
    $resolver = app(EmployeeScheduleResolver::class);

    $wednesday = $resolver->resolve($employee, '2026-11-18');
    $saturdayResult = $resolver->resolve($employee, '2026-11-21');
    $sunday = $resolver->resolve($employee, '2026-11-22');

    expect($wednesday['source_type'])->toBe('group_schedule')
        ->and($wednesday['late_tolerance_minutes'])->toBe(10)
        ->and($wednesday['scheduled_start_at']->format('H:i'))->toBe('07:00')
        ->and($wednesday['scheduled_end_at']->format('H:i'))->toBe('15:30')
        ->and($wednesday['attendance_group_id'])->toBe($group->id)
        ->and($wednesday['group_revision_key'])->not->toBeNull()
        ->and($saturdayResult['work_shift_id'])->toBe($saturday->id)
        ->and($saturdayResult['scheduled_start_at']->format('H:i'))->toBe('08:00')
        ->and($sunday['source_type'])->toBe('group_schedule')
        ->and($sunday['is_working_day'])->toBeFalse();
});

it('gives an individual weekly schedule priority over the group schedule', function () {
    $employee = f3Employee();
    $group = f3Group();
    $groupShift = WorkShift::factory()->create();
    $individualShift = WorkShift::factory()->create(['start_time' => '09:00:00', 'end_time' => '17:00:00']);
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, $groupShift);
    $individual = f3IndividualSchedule($employee, $individualShift, 3);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['source_type'])->toBe('weekly_schedule')
        ->and($resolved['source_id'])->toBe($individual->id)
        ->and($resolved['late_tolerance_minutes'])->toBeNull()
        ->and($resolved['work_shift_id'])->toBe($individualShift->id)
        ->and($resolved['attendance_group_id'])->toBeNull();
});

it('gives an individual exception priority over individual and group schedules', function () {
    $employee = f3Employee();
    $group = f3Group();
    $shift = WorkShift::factory()->create();
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, $shift);
    f3IndividualSchedule($employee, $shift, 3);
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

it('does not use regular group fallback for shift or non attendance groups', function (array $groupAttributes) {
    $employee = f3Employee();
    $group = f3Group($groupAttributes);
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, WorkShift::factory()->create());

    expect(app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18')['source_type'])->toBe('none');
})->with([
    'shift employee' => [['schedule_mode' => AttendanceScheduleMode::Shift]],
    'non attendance' => [['is_attendance_required' => false]],
]);

it('preserves legacy individual behavior without a group assignment', function () {
    $employee = f3Employee();
    $shift = WorkShift::factory()->create();
    $schedule = f3IndividualSchedule($employee, $shift, 3);

    expect(app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18'))
        ->source_type->toBe('weekly_schedule')
        ->source_id->toBe($schedule->id);
});

it('resolves historical membership as of the work date with half open boundaries', function () {
    $employee = f3Employee();
    $oldGroup = f3Group(['name' => 'Old Group']);
    $newGroup = f3Group(['name' => 'New Group']);
    $oldShift = WorkShift::factory()->create(['start_time' => '07:00:00', 'end_time' => '15:00:00']);
    $newShift = WorkShift::factory()->create(['start_time' => '08:00:00', 'end_time' => '16:00:00']);
    f3AssignGroup($employee, $oldGroup, '2026-01-01', '2026-11-20');
    f3AssignGroup($employee, $newGroup, '2026-11-20');
    f3GroupRevision($oldGroup, $oldShift, '2026-01-01');
    f3GroupRevision($newGroup, $newShift, '2026-11-20');
    $resolver = app(EmployeeScheduleResolver::class);

    expect($resolver->resolve($employee, '2026-11-19')['attendance_group_id'])->toBe($oldGroup->id)
        ->and($resolver->resolve($employee, '2026-11-20')['attendance_group_id'])->toBe($newGroup->id);
});

it('resolves historical group revisions as of date with half open boundaries', function () {
    $employee = f3Employee();
    $group = f3Group();
    $oldShift = WorkShift::factory()->create(['start_time' => '07:00:00', 'end_time' => '15:00:00']);
    $newShift = WorkShift::factory()->create(['start_time' => '08:00:00', 'end_time' => '16:00:00']);
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, $oldShift, '2026-01-01', '2026-11-20');
    f3GroupRevision($group, $newShift, '2026-11-20');
    $resolver = app(EmployeeScheduleResolver::class);

    expect($resolver->resolve($employee, '2026-11-19')['work_shift_id'])->toBe($oldShift->id)
        ->and($resolver->resolve($employee, '2026-11-20')['work_shift_id'])->toBe($newShift->id);
});

it('throws explicit conflicts for overlapping group assignments', function () {
    $employee = f3Employee();
    $first = f3Group();
    $second = f3Group();
    f3AssignGroup($employee, $first, '2026-01-01');
    f3AssignGroup($employee, $second, '2026-11-01');

    expect(fn () => app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18'))
        ->toThrow(InvalidArgumentException::class, 'lebih dari satu kelompok absensi');
});

it('throws explicit conflicts for overlapping group revisions at the same priority', function () {
    $employee = f3Employee();
    $group = f3Group();
    $firstShift = WorkShift::factory()->create();
    $secondShift = WorkShift::factory()->create(['start_time' => '08:00:00', 'end_time' => '16:00:00']);
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, $firstShift, '2026-01-01');
    AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'weekday' => 3,
        'work_shift_id' => $secondShift->id,
        'effective_from' => '2026-11-01',
        'revision_key' => (string) Str::uuid(),
    ]);

    expect(fn () => app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18'))
        ->toThrow(InvalidArgumentException::class, 'lebih dari satu jadwal kelompok');
});

it('falls back to one global occurrence when the primary unit has no unit specific rule', function () {
    $employee = f3Employee();
    $group = f3Group();
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, WorkShift::factory()->create());
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    EmployeeUnit::factory()->create(['employee_id' => $employee->id, 'school_unit_id' => $firstUnit->id, 'is_primary' => true]);
    EmployeeUnit::factory()->create(['employee_id' => $employee->id, 'school_unit_id' => $secondUnit->id, 'is_primary' => false]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['source_type'])->toBe('group_schedule')
        ->and($resolved['school_unit_id'])->toBeNull()
        ->and($resolved['employee_id'])->toBe($employee->id);
});

it('supports overnight group sources and timestamp candidates', function () {
    $employee = f3Employee();
    $group = f3Group();
    $night = WorkShift::factory()->overnight()->create(['start_time' => '23:00:00', 'end_time' => '07:00:00']);
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, $night);
    $resolver = app(EmployeeScheduleResolver::class);
    $resolved = $resolver->resolve($employee, '2026-11-18');
    $candidates = $resolver->candidatesForTimestamp($employee, '2026-11-19 01:00:00 Asia/Jakarta');

    expect($resolved['scheduled_end_at']->toDateTimeString())->toBe('2026-11-19 07:00:00')
        ->and($candidates)->toHaveCount(1)
        ->and($candidates->first()['work_date'])->toBe('2026-11-18');
});

it('keeps resolve many and range results in parity with resolve', function () {
    $employee = f3Employee();
    $group = f3Group();
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, WorkShift::factory()->create());
    $resolver = app(EmployeeScheduleResolver::class);
    $single = $resolver->resolve($employee, '2026-11-18');
    $many = $resolver->resolveMany([$employee->id], '2026-11-18')->get($employee->id);
    $range = $resolver->resolveRange($employee, '2026-11-18', '2026-11-22');

    $normalize = fn (array $result): array => [
        ...$result,
        'scheduled_start_at' => $result['scheduled_start_at']?->toDateTimeString(),
        'scheduled_end_at' => $result['scheduled_end_at']?->toDateTimeString(),
    ];

    expect($normalize($many))->toBe($normalize($single))
        ->and($normalize($range->get('2026-11-18')))->toBe($normalize($single))
        ->and($range->get('2026-11-22')['source_type'])->toBe('group_schedule')
        ->and($range->get('2026-11-22')['is_working_day'])->toBeFalse();
});

it('keeps resolve many query count bounded as employee count grows', function () {
    $group = f3Group();
    $shiftGroup = f3Group(['schedule_mode' => AttendanceScheduleMode::Shift]);
    f3GroupRevision($group, WorkShift::factory()->create());
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();

    $countQueries = function (int $count) use ($group, $shiftGroup, $firstUnit, $secondUnit): int {
        $employees = Employee::factory()->count($count)->create(['joined_at' => '2025-01-01']);
        foreach ($employees->values() as $index => $employee) {
            f3AssignGroup($employee, $index % 2 === 0 ? $group : $shiftGroup);

            if ($index === 0) {
                EmployeeUnit::factory()->create(['employee_id' => $employee->id, 'school_unit_id' => $firstUnit->id, 'is_primary' => true]);
                EmployeeUnit::factory()->create(['employee_id' => $employee->id, 'school_unit_id' => $secondUnit->id, 'is_primary' => false]);
            }
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(EmployeeScheduleResolver::class)->resolveMany($employees->pluck('id'), '2026-11-18');
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queryCount;
    };

    expect($countQueries(1))->toBe($countQueries(20));
});

it('keeps one month range query count bounded', function () {
    $employee = f3Employee();
    $group = f3Group();
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, WorkShift::factory()->create());
    DB::flushQueryLog();
    DB::enableQueryLog();
    $results = app(EmployeeScheduleResolver::class)->resolveRange($employee, '2026-11-01', '2026-11-30');
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($results)->toHaveCount(30)
        ->and($queryCount)->toBeLessThanOrEqual(9);
});

it('shows Jadwal Kelompok with individual exception actions in the existing schedule calendar', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $employee = f3Employee(['name' => 'Ahmad Testing']);
    $group = f3Group(['name' => 'Guru']);
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, WorkShift::factory()->create());

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSee('Jadwal Kelompok')
        ->assertSee('Ganti Shift')
        ->assertSee('Libur Khusus')
        ->assertSee('Lihat Kelompok');
});

it('does not mutate database state while resolving', function () {
    $employee = f3Employee();
    $group = f3Group();
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, WorkShift::factory()->create());
    $before = [
        EmployeeAttendanceGroupAssignment::query()->count(),
        AttendanceGroupWorkSchedule::query()->count(),
        DB::table('employee_attendance_group_assignments')->max('updated_at'),
        DB::table('attendance_group_work_schedules')->max('updated_at'),
    ];

    app(EmployeeScheduleResolver::class)->resolveRange($employee, '2026-11-01', '2026-11-30');

    expect([
        EmployeeAttendanceGroupAssignment::query()->count(),
        AttendanceGroupWorkSchedule::query()->count(),
        DB::table('employee_attendance_group_assignments')->max('updated_at'),
        DB::table('attendance_group_work_schedules')->max('updated_at'),
    ])->toBe($before);
});

it('documents that Replace on a group holiday remains rejected until F5', function () {
    $employee = f3Employee();
    $group = f3Group();
    f3AssignGroup($employee, $group);
    f3GroupRevision($group, WorkShift::factory()->create());
    $replacement = WorkShift::factory()->create(['start_time' => '09:00:00', 'end_time' => '12:00:00']);

    expect(fn () => app(ScheduleExceptionService::class)->create(
        $employee->id,
        '2026-11-22',
        ScheduleExceptionType::Replace,
        'Masuk khusus hari Minggu.',
        $replacement->id,
    ))->toThrow(ValidationException::class, 'replace hanya dapat dibuat pada hari reguler bekerja');
});
