<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\User;
use App\Services\EmployeeAttendanceGroupService;
use Carbon\CarbonImmutable;
use Database\Seeders\AttendanceGroupSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-19 08:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function f1Administrator(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

/** @param array<string, mixed> $overrides */
function f1Employee(array $overrides = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ], $overrides));
}

/** @param array<string, mixed> $overrides */
function f1Group(array $overrides = []): AttendanceGroup
{
    return AttendanceGroup::factory()->create(array_merge([
        'is_active' => true,
        'is_attendance_required' => true,
    ], $overrides));
}

it('creates an initial assignment with actor and reason', function () {
    $admin = f1Administrator();
    $employee = f1Employee();
    $group = f1Group(['code' => 'F1-GURU', 'name' => 'Guru']);

    $assignment = app(EmployeeAttendanceGroupService::class)->assign(
        $employee->id,
        $group->id,
        '2026-11-19',
        $admin->id,
        'Penetapan awal kelompok absensi.',
    );

    expect($assignment->employee_id)->toBe($employee->id)
        ->and($assignment->attendance_group_id)->toBe($group->id)
        ->and($assignment->effective_from->toDateString())->toBe('2026-11-19')
        ->and($assignment->effective_until)->toBeNull()
        ->and($assignment->created_by)->toBe($admin->id)
        ->and($assignment->reason)->toBe('Penetapan awal kelompok absensi.');
});

it('uses the requested effective date for a future assignment', function () {
    $assignment = app(EmployeeAttendanceGroupService::class)->assign(
        f1Employee()->id,
        f1Group()->id,
        '2026-12-01',
        f1Administrator()->id,
        'Penetapan mulai bulan depan.',
    );

    expect($assignment->effective_from->toDateString())->toBe('2026-12-01');
});

it('treats effective_until as an exclusive boundary', function () {
    $service = app(EmployeeAttendanceGroupService::class);
    $employee = f1Employee(['ended_at' => '2026-11-30']);
    $group = f1Group();

    $assignment = $service->assign($employee->id, $group->id, '2026-11-20', f1Administrator()->id, 'Penetapan dengan akhir masa kerja.');

    expect($assignment->effective_until->toDateString())->toBe('2026-12-01')
        ->and($service->groupOn($employee->id, '2026-11-30')?->id)->toBe($group->id)
        ->and($service->groupOn($employee->id, '2026-12-01'))->toBeNull();
});

it('preserves the previous period when changing groups', function () {
    $service = app(EmployeeAttendanceGroupService::class);
    $employee = f1Employee();
    $oldGroup = f1Group(['code' => 'F1-OLD', 'name' => 'Guru']);
    $newGroup = f1Group(['code' => 'F1-NEW', 'name' => 'Satpam', 'schedule_mode' => AttendanceScheduleMode::Shift]);
    $adminId = f1Administrator()->id;

    $initial = $service->assign($employee->id, $oldGroup->id, '2026-11-19', $adminId, 'Penetapan awal.');
    $changed = $service->change($employee->id, $newGroup->id, '2026-11-20', $adminId, 'Mutasi ke satpam.');

    expect(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->count())->toBe(2)
        ->and($initial->refresh()->effective_until->toDateString())->toBe('2026-11-20')
        ->and($initial->attendance_group_id)->toBe($oldGroup->id)
        ->and($changed->effective_from->toDateString())->toBe('2026-11-20')
        ->and($changed->effective_until)->toBeNull()
        ->and($service->history($employee->id)->pluck('attendance_group_id')->all())->toContain($oldGroup->id, $newGroup->id);
});

it('rejects an overlapping replacement period', function () {
    $service = app(EmployeeAttendanceGroupService::class);
    $employee = f1Employee();
    $adminId = f1Administrator()->id;
    $oldGroup = f1Group();
    $newGroup = f1Group();

    $service->assign($employee->id, $oldGroup->id, '2026-11-19', $adminId, 'Penetapan awal.');

    expect(fn () => $service->change($employee->id, $newGroup->id, '2026-11-19', $adminId, 'Perubahan bentrok.'))
        ->toThrow(ValidationException::class);

    expect(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->count())->toBe(1);
});

it('rejects duplicate effective dates at the database level', function () {
    $employee = f1Employee();
    $group = f1Group();
    $adminId = f1Administrator()->id;

    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-11-20',
        'created_by' => $adminId,
    ]);

    expect(fn () => EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-11-20',
        'created_by' => $adminId,
    ]))->toThrow(QueryException::class);
});

it('rejects an inactive attendance group', function () {
    $inactiveGroup = f1Group(['is_active' => false]);

    expect(fn () => app(EmployeeAttendanceGroupService::class)->assign(
        f1Employee()->id,
        $inactiveGroup->id,
        '2026-11-19',
        f1Administrator()->id,
        'Penetapan kelompok nonaktif.',
    ))->toThrow(ValidationException::class);
});

it('rejects retroactive effective dates', function () {
    expect(fn () => app(EmployeeAttendanceGroupService::class)->assign(
        f1Employee()->id,
        f1Group()->id,
        '2026-11-18',
        f1Administrator()->id,
        'Penetapan mundur.',
    ))->toThrow(ValidationException::class);
});

it('protects concurrent initial assignments even without overlap validation alone', function () {
    $service = app(EmployeeAttendanceGroupService::class);
    $employee = f1Employee();
    $group = f1Group();
    $adminId = f1Administrator()->id;

    $service->assign($employee->id, $group->id, '2026-11-19', $adminId, 'Penetapan pertama.');

    expect(fn () => $service->assign($employee->id, $group->id, '2026-11-19', $adminId, 'Penetapan kedua.'))
        ->toThrow(ValidationException::class);

    expect(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->count())->toBe(1);
});

it('retrieves the group effective on a given date', function () {
    $service = app(EmployeeAttendanceGroupService::class);
    $employee = f1Employee();
    $adminId = f1Administrator()->id;
    $guru = f1Group(['code' => 'f1-guru2', 'name' => 'Guru']);
    $satpam = f1Group(['code' => 'f1-satpam', 'name' => 'Satpam', 'schedule_mode' => AttendanceScheduleMode::Shift]);

    $service->assign($employee->id, $guru->id, '2026-11-19', $adminId, 'Penetapan awal.');
    $service->change($employee->id, $satpam->id, '2026-11-20', $adminId, 'Mutasi shift.');

    expect($service->groupOn($employee->id, '2026-11-19')?->code)->toBe('f1-guru2')
        ->and($service->groupOn($employee->id, '2026-11-20')?->code)->toBe('f1-satpam')
        ->and($service->currentGroup($employee->id)?->code)->toBe('f1-guru2');
});

it('does not automatically map existing employees by position', function () {
    $this->seed(AttendanceGroupSeeder::class);

    $teacher = f1Employee(['position' => 'Guru Matematika', 'employment_type' => EmploymentType::Teacher]);
    $guard = f1Employee(['position' => 'Satpam', 'employment_type' => EmploymentType::Staff]);

    expect(EmployeeAttendanceGroupAssignment::query()->count())->toBe(0)
        ->and(app(EmployeeAttendanceGroupService::class)->currentGroup($teacher->id))->toBeNull()
        ->and(app(EmployeeAttendanceGroupService::class)->currentGroup($guard->id))->toBeNull();
});
