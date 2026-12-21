<?php

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\AttendanceScheduleMode;
use App\Enums\ScheduleExceptionType;
use App\Livewire\EmployeeWorkScheduleManagement;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeScheduleResolver;
use App\Services\ScheduleExceptionService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function f5Employee(string $name = 'Ahmad Testing'): Employee
{
    return Employee::factory()->create([
        'name' => $name,
        'joined_at' => '2025-01-01',
    ]);
}

function f5Group(string $name = 'Guru'): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'name' => $name,
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

function f5Assign(Employee $employee, AttendanceGroup $group): void
{
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
    ]);
}

function f5Holiday(AttendanceGroup $group, string $date = '2026-11-21'): AttendanceGroupDateRule
{
    return AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => $date,
        'rule_type' => AttendanceGroupDateRuleType::Holiday,
        'work_shift_id' => null,
        'reason' => 'Libur Bersama Guru',
    ]);
}

function f5IndividualWorking(Employee $employee, WorkShift $shift, int $weekday = 6): EmployeeWorkSchedule
{
    return EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => $weekday,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
}

it('offers Masuk Khusus from a group holiday and opens the existing modal shell', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = f5Employee();
    $group = f5Group();
    f5Assign($employee, $group);
    f5Holiday($group);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('selectCalendarDate', '2026-11-21')
        ->assertSee('Libur Bersama')
        ->assertSee('Kalender Bersama (Guru)')
        ->assertSee('Masuk Khusus')
        ->assertSee('Lihat Kelompok')
        ->call('openExceptionEditor', ScheduleExceptionType::Additional->value)
        ->assertSet('isExceptionFormOpen', true)
        ->assertSee('Unit Bertugas')
        ->assertSee('Shift Kerja')
        ->assertSee('Perubahan ini hanya berlaku untuk Ahmad Testing')
        ->assertSeeHtml('data-testid="schedule-modal"');
});

it('offers individual actions for group weekly days without changing the group schedule', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = f5Employee();
    $group = f5Group();
    $shift = WorkShift::factory()->create();
    f5Assign($employee, $group);
    $revisionKey = (string) Str::uuid();

    AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'weekday' => 6,
        'is_working_day' => false,
        'work_shift_id' => null,
        'effective_from' => '2026-01-01',
        'revision_key' => $revisionKey,
    ]);
    AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'weekday' => 7,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
        'revision_key' => $revisionKey,
    ]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('selectCalendarDate', '2026-11-21')
        ->assertSee('Masuk Khusus')
        ->call('selectCalendarDate', '2026-11-22')
        ->assertSee('Ganti Shift')
        ->assertSee('Libur Khusus');

    expect(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->count())->toBe(2)
        ->and($component->get('selectedDate'))->toBe('2026-11-22');
});

it('creates Additional over a group holiday even when individual weekly is working and leaves another teacher off', function () {
    $group = f5Group();
    $employee = f5Employee();
    $otherTeacher = f5Employee('Guru Lain');
    $regularShift = WorkShift::factory()->create();
    $specialShift = WorkShift::factory()->create([
        'start_time' => '08:00:00',
        'end_time' => '12:00:00',
    ]);
    f5Assign($employee, $group);
    f5Assign($otherTeacher, $group);
    f5IndividualWorking($employee, $regularShift);
    f5Holiday($group);

    $exception = app(ScheduleExceptionService::class)->create(
        $employee->id,
        '2026-11-21',
        ScheduleExceptionType::Additional,
        'Masuk khusus mengajar',
        workShiftId: $specialShift->id,
    );
    $resolver = app(EmployeeScheduleResolver::class);

    expect($exception->exception_type)->toBe(ScheduleExceptionType::Additional)
        ->and($resolver->resolveBaseline($employee, '2026-11-21')['source_type'])->toBe('group_date_rule')
        ->and($resolver->resolve($employee, '2026-11-21')['source_type'])->toBe('additional')
        ->and($resolver->resolve($otherTeacher, '2026-11-21')['is_working_day'])->toBeFalse()
        ->and(ScheduleException::query()->where('employee_id', $otherTeacher->id)->count())->toBe(0);
});

it('keeps direct model and service Additional guards aligned with the effective group baseline', function () {
    $group = f5Group();
    $employee = f5Employee();
    $shift = WorkShift::factory()->create();
    f5Assign($employee, $group);
    f5IndividualWorking($employee, $shift);
    f5Holiday($group);

    $exception = ScheduleException::query()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-21',
        'exception_type' => ScheduleExceptionType::Additional,
        'work_shift_id' => $shift->id,
        'reason' => 'Direct write tetap mengikuti baseline efektif',
    ]);

    expect($exception->exists)->toBeTrue()
        ->and($exception->exception_type)->toBe(ScheduleExceptionType::Additional);
});

it('edits an active exception by voiding and replacing while preserving history', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = f5Employee();
    $group = f5Group();
    $firstShift = WorkShift::factory()->create(['code' => 'KHUSUS-1']);
    $secondShift = WorkShift::factory()->create(['code' => 'KHUSUS-2']);
    f5Assign($employee, $group);
    f5Holiday($group);
    $original = app(ScheduleExceptionService::class)->create(
        $employee->id,
        '2026-11-21',
        ScheduleExceptionType::Additional,
        'Jadwal pertama',
        workShiftId: $firstShift->id,
        actorId: $admin->id,
    );

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('selectCalendarDate', '2026-11-21')
        ->call('editException', $original->id)
        ->assertSet('editingExceptionId', $original->id)
        ->set('exceptionShiftId', (string) $secondShift->id)
        ->set('exceptionReason', 'Jadwal khusus diubah')
        ->call('previewException')
        ->call('saveException')
        ->assertDispatched('annur-toast', message: 'Jadwal khusus berhasil diubah.', type: 'success');

    $replacement = ScheduleException::query()->where('replaces_exception_id', $original->id)->first();

    expect($original->fresh()?->voided_at)->not->toBeNull()
        ->and($replacement)->not->toBeNull()
        ->and($replacement?->work_shift_id)->toBe($secondShift->id)
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(2)
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->active()->count())->toBe(1);
});

it('previews and confirms cancellation back to group holiday with the Admin reason', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = f5Employee();
    $group = f5Group();
    $shift = WorkShift::factory()->create();
    f5Assign($employee, $group);
    f5Holiday($group);
    $exception = app(ScheduleExceptionService::class)->create(
        $employee->id,
        '2026-11-21',
        ScheduleExceptionType::Additional,
        'Masuk untuk pelatihan',
        workShiftId: $shift->id,
        actorId: $admin->id,
    );

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('requestVoidException', $exception->id)
        ->assertSet('isVoidFormOpen', true)
        ->set('voidReason', 'Pelatihan dibatalkan Admin')
        ->call('previewVoidException')
        ->assertSet('isConfirmationOpen', true)
        ->assertSee('Libur Bersama')
        ->call('confirmVoidException')
        ->assertDispatched('annur-toast', message: 'Jadwal khusus berhasil dibatalkan.', type: 'success');

    expect($component->get('pendingExceptionId'))->toBeNull()
        ->and($exception->fresh()?->void_reason)->toBe('Pelatihan dibatalkan Admin')
        ->and(app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21')['source_type'])->toBe('group_date_rule');
});

it('rejects stale cancellation confirmation after the group calendar changes', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = f5Employee();
    $group = f5Group();
    $specialShift = WorkShift::factory()->create();
    $groupShift = WorkShift::factory()->create();
    f5Assign($employee, $group);
    $holiday = f5Holiday($group);
    $exception = app(ScheduleExceptionService::class)->create(
        $employee->id,
        '2026-11-21',
        ScheduleExceptionType::Additional,
        'Masuk khusus',
        workShiftId: $specialShift->id,
    );
    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('requestVoidException', $exception->id)
        ->set('voidReason', 'Batalkan jadwal')
        ->call('previewVoidException');

    DB::table('attendance_group_date_rules')->where('id', $holiday->id)->update([
        'voided_at' => now(),
        'voided_by' => $admin->id,
        'void_reason' => 'Kalender diperbarui',
    ]);
    AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'rule_type' => AttendanceGroupDateRuleType::Working,
        'work_shift_id' => $groupShift->id,
        'reason' => 'Menjadi hari kerja bersama',
    ]);

    $component
        ->call('confirmVoidException')
        ->assertHasErrors(['confirmation'])
        ->assertSet('confirmationToken', null);

    expect($exception->fresh()?->voided_at)->toBeNull();
});

it('keeps historical group dates read only', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = f5Employee();
    $group = f5Group();
    f5Assign($employee, $group);
    f5Holiday($group, '2026-11-19');

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('selectCalendarDate', '2026-11-19')
        ->assertSee('Jadwal historis hanya dapat dilihat.')
        ->assertDontSeeHtml('wire:click="openExceptionEditor(\'additional\')"');
});

it('rejects replay and double submit of an exception confirmation token', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = f5Employee();
    $group = f5Group();
    $shift = WorkShift::factory()->create();
    f5Assign($employee, $group);
    f5Holiday($group);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('selectCalendarDate', '2026-11-21')
        ->call('openExceptionEditor', ScheduleExceptionType::Additional->value)
        ->set('exceptionShiftId', (string) $shift->id)
        ->set('exceptionReason', 'Konfirmasi satu kali')
        ->call('previewException')
        ->call('saveException')
        ->call('saveException')
        ->assertHasErrors(['confirmation']);

    expect(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(1)
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->active()->count())->toBe(1);
});

it('forbids non Admin users from managing employee schedules', function () {
    $employeeUser = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

    Livewire::actingAs($employeeUser)
        ->test(EmployeeWorkScheduleManagement::class)
        ->assertForbidden();
});
