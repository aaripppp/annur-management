<?php

use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeWorkSchedule;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeScheduleResolver;
use Database\Seeders\AttendanceGroupSeeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

beforeEach(function () {
    Date::setTestNow('2026-11-19 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

it('keeps the employee schedule resolver independent from group work schedules', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 4,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-11-01',
        'revision_key' => (string) Str::uuid(),
    ]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-19');

    expect($resolved['source_type'])->toBe('weekly_schedule')
        ->and($resolved['work_shift_id'])->toBe($shift->id);
});

it('keeps F1 groups and employee assignments unchanged', function () {
    $this->seed(AttendanceGroupSeeder::class);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $guru = AttendanceGroup::query()->where('code', 'guru')->firstOrFail();
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $assignment = EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $guru->id,
        'effective_from' => '2026-11-19',
        'created_by' => $admin->id,
    ]);

    expect(AttendanceGroup::query()->count())->toBe(6)
        ->and($assignment->refresh()->attendance_group_id)->toBe($guru->id)
        ->and($employee->attendanceGroupAssignments()->count())->toBe(1);
});
