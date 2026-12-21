<?php

use App\Enums\AttendanceScheduleMode;
use App\Livewire\EmployeeManagement;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\User;
use App\Services\EmployeeAttendanceGroupService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-19 08:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function f1UiAdministrator(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

/** @param array<string, mixed> $overrides */
function f1UiGroup(array $overrides = []): AttendanceGroup
{
    return AttendanceGroup::factory()->create(array_merge(['is_active' => true], $overrides));
}

/** @param array<string, mixed> $overrides */
function f1UiEmployee(array $overrides = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ], $overrides));
}

it('allows an administrator to assign a group when creating an employee', function () {
    $admin = f1UiAdministrator();
    $group = f1UiGroup(['code' => 'UI-GURU', 'name' => 'Guru']);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'PEG-GROUP-1')
        ->set('name', 'Ahmad Group')
        ->set('employmentType', 'teacher')
        ->set('joinedAt', '2025-01-01')
        ->set('attendanceGroupId', (string) $group->id)
        ->set('attendanceGroupEffectiveFrom', '2026-11-19')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    $employee = Employee::query()->where('employee_number', 'PEG-GROUP-1')->firstOrFail();

    expect(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->count())->toBe(1)
        ->and($employee->attendanceGroupAssignments()->first()->attendance_group_id)->toBe($group->id)
        ->and($employee->attendanceGroupAssignments()->first()->created_by)->toBe($admin->id);
});

it('allows an administrator to preview and confirm a group change through the component', function () {
    $admin = f1UiAdministrator();
    $employee = f1UiEmployee();
    $guru = f1UiGroup(['code' => 'UI-GURU2', 'name' => 'Guru']);
    $satpam = f1UiGroup([
        'code' => 'UI-SATPAM',
        'name' => 'Satpam',
        'schedule_mode' => AttendanceScheduleMode::Shift,
    ]);

    app(EmployeeAttendanceGroupService::class)->assign($employee->id, $guru->id, '2026-11-19', $admin->id, 'Penetapan awal.');

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openAttendanceGroupForm', $employee->id)
        ->set('attendanceGroupId', (string) $satpam->id)
        ->set('attendanceGroupEffectiveFrom', '2026-11-20')
        ->set('attendanceGroupReason', 'Mutasi tugas.')
        ->call('previewAttendanceGroupChange')
        ->assertSet('isAttendanceGroupConfirmOpen', true)
        ->call('confirmAttendanceGroupChange')
        ->assertSet('isAttendanceGroupConfirmOpen', false);

    expect(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->count())->toBe(2)
        ->and(app(EmployeeAttendanceGroupService::class)->groupOn($employee->id, '2026-11-20')?->id)->toBe($satpam->id);
});

it('blocks a pegawai account from changing attendance groups', function () {
    $employee = f1UiEmployee();
    $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);
    $employee->update(['user_id' => $user->id]);

    Livewire::actingAs($user)
        ->test(EmployeeManagement::class)
        ->assertForbidden();
});

it('shows Belum Diatur for an existing employee without a group', function () {
    $employee = f1UiEmployee(['name' => 'Belum Diatur Pegawai']);

    Livewire::actingAs(f1UiAdministrator())
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->assertSeeHtml('>Belum Diatur</p>');
});

it('shows the active group on the employee list', function () {
    $admin = f1UiAdministrator();
    $employee = f1UiEmployee(['name' => 'Ahmad Testing']);
    $group = f1UiGroup(['code' => 'UI-LIST', 'name' => 'Satpam', 'schedule_mode' => AttendanceScheduleMode::Shift]);

    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-11-19',
        'created_by' => $admin->id,
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->assertSeeHtml('>Satpam</p>')
        ->assertSeeHtml('>Wajib Absensi</p>');
});

it('shows compact group history on the employee detail modal', function () {
    $admin = f1UiAdministrator();
    $employee = f1UiEmployee();
    $guru = f1UiGroup(['code' => 'UI-HIST-1', 'name' => 'Guru']);
    $satpam = f1UiGroup(['code' => 'UI-HIST-2', 'name' => 'Satpam']);
    $service = app(EmployeeAttendanceGroupService::class);

    $service->assign($employee->id, $guru->id, '2026-11-19', $admin->id, 'Penetapan awal.');
    $service->change($employee->id, $satpam->id, '2026-11-20', $admin->id, 'Mutasi tugas.');

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->assertSee('Riwayat Kelompok Absensi')
        ->assertSeeHtml('>Guru</p>')
        ->assertSeeHtml('>Satpam</p>')
        ->assertSee('Mutasi tugas.');
});

it('validates reason and effective date before previewing a change', function () {
    $admin = f1UiAdministrator();
    $employee = f1UiEmployee();
    $group = f1UiGroup();

    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openAttendanceGroupForm', $employee->id)
        ->set('attendanceGroupId', (string) $group->id)
        ->set('attendanceGroupEffectiveFrom', '2026-11-19')
        ->set('attendanceGroupReason', '')
        ->call('previewAttendanceGroupChange')
        ->assertHasErrors(['attendanceGroupReason']);

    $component
        ->set('attendanceGroupReason', 'Perubahan valid.')
        ->set('attendanceGroupEffectiveFrom', '2026-11-18')
        ->call('previewAttendanceGroupChange')
        ->assertHasErrors(['attendance_group_effective_from']);

    expect(EmployeeAttendanceGroupAssignment::query()->count())->toBe(0);
});

it('keeps employee list queries bounded after eager loading attendance groups', function () {
    $admin = f1UiAdministrator();
    $group = f1UiGroup();

    $createWithGroup = function (int $count) use ($group, $admin): void {
        foreach (Employee::factory()->count($count)->create(['joined_at' => '2025-01-01']) as $employee) {
            EmployeeAttendanceGroupAssignment::factory()->create([
                'employee_id' => $employee->id,
                'attendance_group_id' => $group->id,
                'effective_from' => '2026-11-19',
                'created_by' => $admin->id,
            ]);
        }
    };

    $countSelects = function () use ($admin): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::actingAs($admin)->test(EmployeeManagement::class)->html();

        return collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select'))
            ->count();
    };

    $createWithGroup(1);
    $oneEmployeeQueries = $countSelects();

    $createWithGroup(14);
    $fifteenEmployeeQueries = $countSelects();

    expect($oneEmployeeQueries)->toBe($fifteenEmployeeQueries);
});
