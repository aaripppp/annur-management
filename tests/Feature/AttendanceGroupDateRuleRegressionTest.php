<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\ScheduleExceptionType;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\WorkShift;
use App\Services\EmployeeScheduleResolver;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function f4RegressionGroup(): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

it('preserves F1 attendance group assignments', function () {
    $assignment = EmployeeAttendanceGroupAssignment::factory()->create([
        'attendance_group_id' => f4RegressionGroup()->id,
        'effective_from' => '2026-01-01',
    ]);

    expect($assignment->attendanceGroup)->not->toBeNull()
        ->and(EmployeeAttendanceGroupAssignment::query()->activeOn('2026-11-21')->count())->toBe(1);
});

it('preserves F2 group weekly work schedules', function () {
    $group = f4RegressionGroup();
    $shift = WorkShift::factory()->create();
    $schedule = AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'weekday' => 6,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);

    expect(AttendanceGroupWorkSchedule::query()->effectiveOn('2026-11-21')->first()->id)->toBe($schedule->id);
});

it('preserves F3 regular group fallback in the resolver', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $group = f4RegressionGroup();
    $shift = WorkShift::factory()->create();
    EmployeeAttendanceGroupAssignment::factory()->create(['employee_id' => $employee->id, 'attendance_group_id' => $group->id, 'effective_from' => '2026-01-01']);
    AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'weekday' => 6,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);

    expect(app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21')['source_type'])->toBe('group_schedule');
});

it('preserves existing individual weekly schedules without group membership', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $schedule = EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 6,
        'effective_from' => '2026-01-01',
    ]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('weekly_schedule')
        ->and($resolved['source_id'])->toBe($schedule->id);
});

it('preserves existing schedule exception priority', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    EmployeeWorkSchedule::factory()->create(['employee_id' => $employee->id, 'weekday' => 6, 'effective_from' => '2026-01-01']);
    $exception = ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-21',
        'exception_type' => ScheduleExceptionType::DayOff,
    ]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21');

    expect($resolved['source_type'])->toBe('day_off')
        ->and($resolved['source_id'])->toBe($exception->id);
});
