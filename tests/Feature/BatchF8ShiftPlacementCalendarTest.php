<?php

use App\Enums\AttendanceScheduleMode;
use App\Livewire\EmployeeManagement;
use App\Livewire\EmployeeWorkScheduleManagement;
use App\Livewire\WorkShiftManagement;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeUnitAssignmentService;
use App\Services\EmployeeWorkScheduleService;
use App\Services\WorkShiftService;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function f8Admin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

function f8Unit(string $name, bool $isActive = true): SchoolUnit
{
    return SchoolUnit::factory()->create(['name' => $name, 'is_active' => $isActive]);
}

function f8Employee(string $joinedAt = '2026-01-01'): Employee
{
    return Employee::factory()->create(['joined_at' => $joinedAt]);
}

function f8AssignmentService(): EmployeeUnitAssignmentService
{
    return app(EmployeeUnitAssignmentService::class);
}

function f8CreateEmployeeThroughForm(User $admin, string $number, array $unitIds = [], ?string $primaryUnitId = null): void
{
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', $number)
        ->set('name', 'Pegawai '.$number)
        ->set('joinedAt', '2026-01-01')
        ->set('placementEffectiveFrom', '2026-11-20')
        ->set('placementUnitIds', $unitIds)
        ->set('placementPrimaryUnitId', $primaryUnitId === null ? '' : (string) $primaryUnitId)
        ->call('saveEmployee');

    $component->assertHasNoErrors();
}

it('creates a shift without any code input', function () {
    $admin = f8Admin();

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('openCreate')
        ->assertDontSeeHtml('wire:model="code"')
        ->set('name', 'Pagi')
        ->set('startTime', '06:00')
        ->set('endTime', '14:00')
        ->call('save')
        ->assertHasNoErrors();

    expect(WorkShift::query()->where('name', 'Pagi')->value('code'))->toBe('PAGI');
});

it('generates unique automatic codes for duplicate names', function () {
    $service = app(WorkShiftService::class);

    $first = $service->create(null, null, 'Pagi', '06:00', '14:00', false);
    $second = $service->create(null, null, 'Pagi', '14:00', '22:00', false);
    $third = $service->create(null, null, 'Pagi', '22:00', '06:00', true);

    expect($first->code)->toBe('PAGI')
        ->and($second->code)->toBe('PAGI-2')
        ->and($third->code)->toBe('PAGI-3');
});

it('keeps automatic codes inside the database length and scope constraints', function () {
    $service = app(WorkShiftService::class);
    $unit = f8Unit('SD');
    $name = str_repeat('Shift Panjang ', 6);

    $global = $service->create(null, null, $name, '06:00', '14:00', false);
    $globalDuplicate = $service->create(null, null, $name, '14:00', '22:00', false);
    $unitShift = $service->create($unit->id, null, $name, '06:00', '14:00', false);

    expect(strlen($global->code))->toBeLessThanOrEqual(30)
        ->and(strlen($globalDuplicate->code))->toBeLessThanOrEqual(30)
        ->and($global->code)->not->toBe($globalDuplicate->code)
        ->and($unitShift->code)->toBe($global->code)
        ->and(WorkShift::query()->whereNull('school_unit_id')->where('code', $global->code)->count())->toBe(1)
        ->and(WorkShift::query()->where('school_unit_id', $unit->id)->where('code', $unitShift->code)->count())->toBe(1);
});

it('does not regenerate or accept a changed code when editing', function () {
    $admin = f8Admin();
    $shift = WorkShift::factory()->create(['code' => 'HISTORI', 'name' => 'Lama']);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('code', 'DITIMPA')
        ->set('name', 'Baru')
        ->call('save')
        ->assertHasNoErrors();

    expect($shift->refresh()->code)->toBe('HISTORI')
        ->and($shift->name)->toBe('Baru');
});

it('keeps duplicate name creation safe through the shift form', function () {
    $admin = f8Admin();
    $component = Livewire::actingAs($admin)->test(WorkShiftManagement::class);

    foreach (['06:00', '14:00'] as $startTime) {
        $component
            ->call('openCreate')
            ->set('name', 'Siang')
            ->set('startTime', $startTime)
            ->set('endTime', $startTime === '06:00' ? '14:00' : '22:00')
            ->call('save')
            ->assertHasNoErrors();
    }

    expect(WorkShift::query()->where('name', 'Siang')->pluck('code')->all())->toBe(['SIANG', 'SIANG-2']);
});

it('keeps shift authorization unchanged', function () {
    $tu = User::factory()->create(['role' => User::ROLE_TU_UNIT]);

    Livewire::actingAs($tu)
        ->test(WorkShiftManagement::class)
        ->assertForbidden();
});

it('allows employee creation with no unit placement', function () {
    $admin = f8Admin();

    f8CreateEmployeeThroughForm($admin, 'F8-001');

    $employee = Employee::query()->where('employee_number', 'F8-001')->firstOrFail();

    expect($employee->unitAssignments()->count())->toBe(0);
});

it('automatically makes a single placement primary on create', function () {
    $admin = f8Admin();
    $unit = f8Unit('TK');

    f8CreateEmployeeThroughForm($admin, 'F8-002', [$unit->id]);

    $assignment = EmployeeUnit::query()->with('schoolUnit')->firstOrFail();

    expect($assignment->school_unit_id)->toBe($unit->id)
        ->and($assignment->is_primary)->toBeTrue()
        ->and($assignment->effective_from->toDateString())->toBe('2026-11-20');
});

it('creates multiple placements in one save with exactly one primary', function () {
    $admin = f8Admin();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');
    $smp = f8Unit('SMP');

    f8CreateEmployeeThroughForm($admin, 'F8-003', [$tk->id, $sd->id, $smp->id], $sd->id);

    $employee = Employee::query()->where('employee_number', 'F8-003')->firstOrFail();

    expect($employee->unitAssignments()->count())->toBe(3)
        ->and($employee->unitAssignments()->where('is_primary', true)->pluck('school_unit_id')->all())->toBe([$sd->id]);
});

it('requires exactly one primary when multiple units are selected', function () {
    $admin = f8Admin();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'F8-004')
        ->set('name', 'Pegawai F8-004')
        ->set('joinedAt', '2026-01-01')
        ->set('placementUnitIds', [$tk->id, $sd->id])
        ->set('placementPrimaryUnitId', '')
        ->call('saveEmployee')
        ->assertHasErrors(['placementPrimaryUnitId']);

    expect(Employee::query()->where('employee_number', 'F8-004')->exists())->toBeFalse();
});

it('prechecks units that are active on the effective reference date', function () {
    $admin = f8Admin();
    $employee = f8Employee();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');
    f8AssignmentService()->assign($employee->id, $tk->id, '2026-01-01', null, true);
    f8AssignmentService()->assign($employee->id, $sd->id, '2026-01-01', null, false);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->assertSet('placementEffectiveFrom', '2026-11-20')
        ->assertSet('placementUnitIds', [$tk->id, $sd->id])
        ->assertSet('placementPrimaryUnitId', (string) $tk->id);
});

it('does not create duplicate history for unchanged edit placements', function () {
    $admin = f8Admin();
    $employee = f8Employee();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');
    f8AssignmentService()->assign($employee->id, $tk->id, '2026-01-01', null, true);
    f8AssignmentService()->assign($employee->id, $sd->id, '2026-01-01', null, false);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($employee->unitAssignments()->count())->toBe(2)
        ->and($employee->unitAssignments()->where('is_primary', true)->count())->toBe(1);
});

it('adds a new unit from employee edit through the service', function () {
    $admin = f8Admin();
    $employee = f8Employee();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');
    f8AssignmentService()->assign($employee->id, $tk->id, '2026-01-01', null, true);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('placementUnitIds', [$tk->id, $sd->id])
        ->set('placementPrimaryUnitId', (string) $tk->id)
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($employee->unitAssignments()->count())->toBe(2)
        ->and($employee->unitAssignments()->where('school_unit_id', $sd->id)->exists())->toBeTrue()
        ->and($employee->unitAssignments()->where('is_primary', true)->value('school_unit_id'))->toBe($tk->id);
});

it('ends a released unit without deleting its history', function () {
    $admin = f8Admin();
    $employee = f8Employee();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');
    $primary = f8AssignmentService()->assign($employee->id, $tk->id, '2026-01-01', null, true);
    $additional = f8AssignmentService()->assign($employee->id, $sd->id, '2026-01-01', null, false);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('placementUnitIds', [$tk->id])
        ->set('placementPrimaryUnitId', (string) $tk->id)
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($additional->fresh()->effective_until?->toDateString())->toBe('2026-11-20')
        ->and(EmployeeUnit::query()->whereKey($additional->id)->exists())->toBeTrue()
        ->and($primary->fresh()->effective_until)->toBeNull();
});

it('auto-promotes the only remaining unit when the primary is released', function () {
    $admin = f8Admin();
    $employee = f8Employee();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');
    $primary = f8AssignmentService()->assign($employee->id, $tk->id, '2026-01-01', null, true);
    f8AssignmentService()->assign($employee->id, $sd->id, '2026-01-01', null, false);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('placementUnitIds', [$sd->id])
        ->set('placementPrimaryUnitId', (string) $sd->id)
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($primary->fresh()->effective_until?->toDateString())->toBe('2026-11-20')
        ->and($employee->unitAssignments()
            ->whereNull('effective_until')
            ->where('is_primary', true)
            ->value('school_unit_id'))->toBe($sd->id)
        ->and($employee->unitAssignments()->count())->toBe(3);
});

it('allows releasing all units without deleting history', function () {
    $admin = f8Admin();
    $employee = f8Employee();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');
    $primary = f8AssignmentService()->assign($employee->id, $tk->id, '2026-01-01', null, true);
    $additional = f8AssignmentService()->assign($employee->id, $sd->id, '2026-01-01', null, false);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('placementUnitIds', [])
        ->set('placementPrimaryUnitId', '')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($primary->fresh()->effective_until?->toDateString())->toBe('2026-11-20')
        ->and($additional->fresh()->effective_until?->toDateString())->toBe('2026-11-20')
        ->and($employee->unitAssignments()->whereNull('effective_until')->count())->toBe(0)
        ->and(EmployeeUnit::query()->count())->toBe(2);
});

it('validates that the primary points to an active selected placement', function () {
    $admin = f8Admin();
    $employee = f8Employee();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');
    $smp = f8Unit('SMP');
    f8AssignmentService()->assign($employee->id, $tk->id, '2026-01-01', null, true);
    f8AssignmentService()->assign($employee->id, $sd->id, '2026-01-01', null, false);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('placementUnitIds', [$tk->id, $sd->id])
        ->set('placementPrimaryUnitId', (string) $smp->id)
        ->call('saveEmployee')
        ->assertHasErrors(['placementPrimaryUnitId']);

    expect($employee->unitAssignments()->count())->toBe(2)
        ->and($employee->unitAssignments()->where('is_primary', true)->value('school_unit_id'))->toBe($tk->id);
});

it('keeps placement effective dates safe against joined_at', function () {
    $admin = f8Admin();
    $unit = f8Unit('SMA');
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'F8-005')
        ->set('name', 'Pegawai F8-005')
        ->set('joinedAt', '2026-12-01')
        ->set('placementUnitIds', [$unit->id])
        ->set('placementEffectiveFrom', '2026-11-19')
        ->call('saveEmployee')
        ->assertHasErrors(['placementEffectiveFrom']);

    expect(Employee::query()->where('employee_number', 'F8-005')->exists())->toBeFalse();

    $component
        ->set('placementEffectiveFrom', '2026-12-01')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect(EmployeeUnit::query()->firstOrFail()->effective_from->toDateString())->toBe('2026-12-01');
});

it('keeps employee placement authorization unchanged', function () {
    $employeeUser = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    f8Employee()->update(['user_id' => $employeeUser->id]);

    Livewire::actingAs($employeeUser)
        ->test(EmployeeManagement::class)
        ->assertForbidden();
});

it('labels primary and additional units with a clear action', function () {
    $admin = f8Admin();
    $employee = f8Employee();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');
    f8AssignmentService()->assign($employee->id, $tk->id, '2026-01-01', null, true);
    f8AssignmentService()->assign($employee->id, $sd->id, '2026-01-01', null, false);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->assertSee('★ Utama')
        ->assertSee('Tambahan')
        ->assertSee('Jadikan Utama');
});

it('opens the existing primary workflow from the labelled action', function () {
    $admin = f8Admin();
    $employee = f8Employee();
    $tk = f8Unit('TK');
    $sd = f8Unit('SD');
    f8AssignmentService()->assign($employee->id, $tk->id, '2026-01-01', null, true);
    $target = f8AssignmentService()->assign($employee->id, $sd->id, '2026-01-01', null, false);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->call('openPrimaryForm', $target->id)
        ->assertSet('isPrimaryFormOpen', true)
        ->assertSet('selectedAssignmentId', $target->id)
        ->call('changePrimary')
        ->assertHasNoErrors();

    expect($employee->unitAssignments()
        ->whereNull('effective_until')
        ->where('is_primary', true)
        ->value('school_unit_id'))->toBe($sd->id);
});

it('uses a high contrast selected date cell', function () {
    $admin = f8Admin();
    $employee = f8Employee();

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSeeHtml('border-primary bg-white text-on-surface ring-2 ring-primary/20 shadow-sm')
        ->assertSeeHtml('bg-primary text-white shadow-sm')
        ->assertDontSeeHtml('bg-primary-container ring-1 ring-primary');
});

it('keeps semantic status badges readable in the selected cell', function () {
    $admin = f8Admin();
    $employee = f8Employee();
    $shift = WorkShift::factory()->create(['name' => 'Reguler', 'start_time' => '07:00', 'end_time' => '15:00']);
    $days = collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => $weekday !== 7,
        'work_shift_id' => $weekday === 7 ? null : $shift->id,
    ])->all();
    app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        $days,
        '2026-11-20',
        null,
        'Jadwal F8',
    );

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSeeHtml('bg-primary-fixed text-on-primary-fixed')
        ->assertSeeHtml('bg-surface-container-high text-on-surface-variant')
        ->assertSee('Masuk')
        ->assertSee('Libur');
});

it('keeps F5 to F7 calendar behavior intact while restyling the selected cell', function () {
    $admin = f8Admin();
    AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    $employee = f8Employee();

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSee('Kalender')
        ->assertSee('Riwayat')
        ->assertSee('Jadwal Kelompok')
        ->assertSeeHtml('data-testid="compact-date-detail"')
        ->assertDontSee('Global');
});
