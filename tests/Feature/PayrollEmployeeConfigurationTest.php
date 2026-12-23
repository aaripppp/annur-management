<?php

use App\Enums\EmployeeGender;
use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\SchoolLevel;
use App\Livewire\EmployeeManagement;
use App\Livewire\PayrollEmployeeConfiguration;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeePayrollComponent;
use App\Models\EmployeeUnit;
use App\Models\PayrollComponent;
use App\Models\SchoolUnit;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

function payroll05User(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function payroll05Component(PayrollCalculationMethod $method, array $overrides = []): PayrollComponent
{
    return PayrollComponent::factory()->create(array_merge([
        'type' => PayrollComponentType::Earning,
        'calculation_method' => $method,
        'tu_can_input_quantity' => false,
        'is_active' => true,
    ], $overrides));
}

it('protects the payroll employee configuration route', function (string $role, string $expected) {
    $actor = payroll05User($role, $role === User::ROLE_TU_UNIT ? ['school_level' => SchoolLevel::SD] : []);

    if ($role === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $actor->id,
            'joined_at' => '2025-01-01',
            'ended_at' => null,
        ]);
    }

    $response = $this->actingAs($actor)->get(route('payroll-employee-configuration.index'));

    match ($expected) {
        'ok' => $response->assertOk(),
        'forbidden' => $response->assertForbidden(),
        'tu' => $response->assertRedirect(route('tu.pending')),
        'employee' => $response->assertRedirect(route('employee.home')),
    };
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, 'ok'],
    'admin payroll' => [User::ROLE_ADMIN_PAYROLL, 'ok'],
    'admin' => [User::ROLE_ADMIN, 'forbidden'],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, 'forbidden'],
    'tu unit' => [User::ROLE_TU_UNIT, 'tu'],
    'employee' => [User::ROLE_EMPLOYEE, 'employee'],
]);

it('only exposes the payroll configuration component to roles with manage payroll', function () {
    $admin = payroll05User(User::ROLE_ADMIN);

    expect(Gate::forUser($admin)->denies('manage-payroll'))->toBeTrue();

    Livewire::actingAs($admin)->test(PayrollEmployeeConfiguration::class)->assertForbidden();

    $superAdmin = payroll05User(User::ROLE_SUPER_ADMIN);

    Livewire::actingAs($superAdmin)->test(PayrollEmployeeConfiguration::class)->assertOk();
});

it('clears an existing bank account from the payroll configuration panel', function (bool $isActive) {
    $employee = Employee::factory()->create();
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank Lama',
        'account_number' => '000112233',
        'account_holder_name' => 'Pemilik Lama',
        'is_active' => $isActive,
    ]);
    $actor = payroll05User();

    Livewire::actingAs($actor)
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('bankName', '')
        ->set('bankAccountNumber', '')
        ->set('bankAccountHolderName', '')
        ->set('bankIsActive', $isActive)
        ->call('save')
        ->assertHasNoErrors();

    expect(EmployeeBankAccount::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
})->with([true, false]);

it('sorts active employees first and newest first within each status group', function () {
    $activeOlder = Employee::factory()->create([
        'name' => 'Aktif Lama',
        'is_active' => true,
        'created_at' => '2026-01-01 08:00:00',
    ]);
    $inactiveOlder = Employee::factory()->create([
        'name' => 'Nonaktif Lama',
        'is_active' => false,
        'created_at' => '2026-02-01 08:00:00',
    ]);
    $activeNewer = Employee::factory()->create([
        'name' => 'Aktif Terbaru',
        'is_active' => true,
        'created_at' => '2026-11-01 08:00:00',
    ]);
    $inactiveNewer = Employee::factory()->create([
        'name' => 'Nonaktif Terbaru',
        'is_active' => false,
        'created_at' => '2026-12-01 08:00:00',
    ]);

    $component = Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->assertSeeInOrder([
            $activeNewer->name,
            $activeOlder->name,
            $inactiveNewer->name,
            $inactiveOlder->name,
        ]);

    $activeNewer->update(['is_active' => false]);

    $component->call('$refresh')
        ->assertSeeInOrder([
            $activeOlder->name,
            $inactiveNewer->name,
            $activeNewer->name,
            $inactiveOlder->name,
        ]);

    $inactiveNewer->update(['is_active' => true]);

    $component->call('$refresh')
        ->assertSeeInOrder([
            $inactiveNewer->name,
            $activeOlder->name,
            $activeNewer->name,
            $inactiveOlder->name,
        ]);
});

it('calculates payroll employee statistics with primary unit and employee status filters', function () {
    $selectedUnit = SchoolUnit::factory()->create();
    $otherUnit = SchoolUnit::factory()->create();
    $maleEmployee = Employee::factory()->create([
        'employee_number' => 'PAYSTAT-M',
        'gender' => EmployeeGender::Male,
        'is_active' => true,
    ]);
    $femaleEmployee = Employee::factory()->create([
        'employee_number' => 'PAYSTAT-F',
        'gender' => EmployeeGender::Female,
        'is_active' => true,
    ]);
    $employeeWithoutGender = Employee::factory()->create([
        'employee_number' => 'PAYSTAT-N',
        'gender' => null,
        'is_active' => false,
    ]);
    $secondaryOnlyEmployee = Employee::factory()->create([
        'employee_number' => 'PAYSTAT-S',
        'gender' => EmployeeGender::Male,
        'is_active' => true,
    ]);

    foreach ([$maleEmployee, $femaleEmployee, $employeeWithoutGender] as $employee) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $selectedUnit->id,
            'effective_from' => '2026-01-01',
            'is_primary' => true,
        ]);
    }

    EmployeeUnit::factory()->create([
        'employee_id' => $maleEmployee->id,
        'school_unit_id' => $otherUnit->id,
        'effective_from' => '2026-01-01',
        'is_primary' => false,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $secondaryOnlyEmployee->id,
        'school_unit_id' => $selectedUnit->id,
        'effective_from' => '2026-01-01',
        'is_primary' => false,
    ]);

    $component = Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->set('search', 'PAYSTAT-')
        ->set('unitFilter', (string) $selectedUnit->id);

    expect($component->viewData('employeeStatistics'))->toBe([
        'total' => 3,
        'male' => 1,
        'female' => 1,
        'active' => 2,
        'inactive' => 1,
    ]);

    $component->set('statusFilter', 'active');

    expect($component->viewData('employeeStatistics'))->toBe([
        'total' => 2,
        'male' => 1,
        'female' => 1,
        'active' => 2,
        'inactive' => 0,
    ]);
});

it('applies employee status sorting before pagination while keeping filters and numbering', function () {
    foreach (range(1, 10) as $index) {
        Employee::factory()->create([
            'name' => 'Pegawai Aktif '.$index,
            'is_active' => true,
            'created_at' => sprintf('2026-01-%02d 08:00:00', $index),
        ]);
    }

    $inactive = Employee::factory()->create([
        'name' => 'Pegawai Nonaktif Terbaru',
        'is_active' => false,
        'created_at' => '2026-12-31 08:00:00',
    ]);

    Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->assertDontSee($inactive->name)
        ->call('setPage', 2)
        ->assertSee($inactive->name)
        ->assertSeeHtml('>11</td>')
        ->set('statusFilter', 'inactive')
        ->assertSet('paginators.page', 1)
        ->assertSee($inactive->name)
        ->set('search', 'Tidak Ditemukan')
        ->assertDontSee($inactive->name);
});

it('shows every active component grouped by earning and deduction without per employee selection', function () {
    $employee = Employee::factory()->create(['name' => 'Pegawai Aktif']);
    $earning = payroll05Component(PayrollCalculationMethod::FixedMonthly, ['name' => 'Tunjangan Tetap']);
    $deduction = payroll05Component(PayrollCalculationMethod::AttendanceQuantityXRate, [
        'name' => 'Potongan Absensi',
        'type' => PayrollComponentType::Deduction,
    ]);
    $manual = payroll05Component(PayrollCalculationMethod::ManualMonthlyAmount, ['name' => 'Insentif Manual']);

    Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->assertSet('isPayrollPanelOpen', true)
        ->assertSee('Pendapatan')
        ->assertSee('Potongan')
        ->assertSee($earning->name)
        ->assertSee($deduction->name)
        ->assertSee($manual->name)
        ->assertSee('Dapat dikoreksi saat Fix Gaji')
        ->assertSeeHtml('id="payroll-fixed-amount-'.$earning->id.'"')
        ->assertSeeHtml('id="payroll-rate-'.$deduction->id.'"')
        ->assertSeeHtml('id="payroll-manual-amount-'.$manual->id.'"');
});

it('summarizes configured components including manual monthly amounts', function () {
    $fixed = payroll05Component(PayrollCalculationMethod::FixedMonthly);
    $manual = payroll05Component(PayrollCalculationMethod::ManualMonthlyAmount);
    $configuredEmployee = Employee::factory()->create(['name' => 'Sudah Dikonfigurasi']);
    $pendingEmployee = Employee::factory()->create(['name' => 'Belum Dikonfigurasi']);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $configuredEmployee->id,
        'payroll_component_id' => $fixed->id,
        'rate' => null,
        'fixed_amount' => 1_000_000,
    ]);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $configuredEmployee->id,
        'payroll_component_id' => $manual->id,
        'rate' => null,
        'fixed_amount' => 0,
    ]);

    $component = Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->assertSee('2 dari 2 terisi')
        ->assertSee('Lengkap')
        ->assertSee('0 dari 2 terisi')
        ->assertSee('2 perlu diisi');

    EmployeePayrollComponent::query()->delete();

    $component->call('openPanel', $pendingEmployee->id)
        ->assertSee('Dapat dikoreksi saat Fix Gaji');

    expect($manual->is_active)->toBeTrue();
});

it('persists explicit zero and removes a configuration only when its field is explicitly cleared', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::FixedMonthly);

    $test = Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '0')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('isPayrollPanelOpen', false);

    $configuration = EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $component->id)
        ->firstOrFail();

    expect((string) $configuration->fixed_amount)->toBe('0.00');

    $test->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('isPayrollPanelOpen', false);

    expect(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('saves, updates, zeros and clears a manual monthly deduction amount', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::ManualMonthlyAmount, [
        'type' => PayrollComponentType::Deduction,
        'name' => 'Potongan Manual',
    ]);

    $test = Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '0')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('isPayrollPanelOpen', false);

    expect((string) EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $component->id)
        ->value('fixed_amount'))->toBe('0.00');

    $test->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '125000')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('isPayrollPanelOpen', false);

    expect((string) EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $component->id)
        ->value('fixed_amount'))->toBe('125000.00');

    $test->call('openPanel', $employee->id)
        ->assertSet('payrollInputs.'.$component->id.'.fixed_amount', '125000.00')
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '-500')
        ->call('save')
        ->assertHasErrors(['payrollInputs.'.$component->id.'.fixed_amount'])
        ->assertSet('isPayrollPanelOpen', true);

    expect((string) EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $component->id)
        ->value('fixed_amount'))->toBe('125000.00');

    $test->call('reloadPayrollPanel')
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('isPayrollPanelOpen', false);

    expect(EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $component->id)
        ->exists())->toBeFalse();
});

it('keeps integer and decimal money values exact through save and reload', function () {
    $employee = Employee::factory()->create();
    $fixed = payroll05Component(PayrollCalculationMethod::FixedMonthly);
    $manual = payroll05Component(PayrollCalculationMethod::ManualMonthlyAmount, [
        'type' => PayrollComponentType::Deduction,
    ]);

    $test = Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$fixed->id.'.fixed_amount', '2500000')
        ->set('payrollInputs.'.$manual->id.'.fixed_amount', '1500.50')
        ->call('save')
        ->assertHasNoErrors();

    expect((string) EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $fixed->id)
        ->value('fixed_amount'))->toBe('2500000.00')
        ->and((string) EmployeePayrollComponent::query()
            ->where('employee_id', $employee->id)
            ->where('payroll_component_id', $manual->id)
            ->value('fixed_amount'))->toBe('1500.50');

    $test->call('openPanel', $employee->id)
        ->assertSet('payrollInputs.'.$fixed->id.'.fixed_amount', '2500000.00')
        ->assertSet('payrollInputs.'.$manual->id.'.fixed_amount', '1500.50')
        ->assertSeeHtml('id="payroll-manual-amount-'.$manual->id.'"')
        ->assertSeeHtml('inputmode="decimal"')
        ->assertSee('raw: "2500000.00"', false)
        ->assertSee('raw: "1500.50"', false)
        ->assertDontSee('JSON.parse', false);
});

it('keeps a configuration untouched when its field is not sent', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::FixedMonthly);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'rate' => null,
        'fixed_amount' => 750_000,
    ]);

    Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id, [])
        ->call('save')
        ->assertHasNoErrors();

    expect((string) EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $component->id)
        ->value('fixed_amount'))->toBe('750000.00');
});

it('keeps each employee payroll tariff independent', function () {
    $first = Employee::factory()->create();
    $second = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::AttendanceQuantityXRate);
    $actor = payroll05User();

    Livewire::actingAs($actor)
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $first->id)
        ->set('payrollInputs.'.$component->id.'.rate', '15000')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::actingAs($actor)
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $second->id)
        ->set('payrollInputs.'.$component->id.'.rate', '22500')
        ->call('save')
        ->assertHasNoErrors();

    expect((string) EmployeePayrollComponent::query()
        ->where('employee_id', $first->id)
        ->where('payroll_component_id', $component->id)
        ->value('rate'))->toBe('15000.00')
        ->and((string) EmployeePayrollComponent::query()
            ->where('employee_id', $second->id)
            ->where('payroll_component_id', $component->id)
            ->value('rate'))->toBe('22500.00');
});

it('saves mixed earning and deduction components regardless of display ordering', function () {
    $employee = Employee::factory()->create();
    $deduction = payroll05Component(PayrollCalculationMethod::FixedMonthly, [
        'name' => 'Potongan Urut Awal',
        'type' => PayrollComponentType::Deduction,
        'sort_order' => 1,
    ]);
    $earning = payroll05Component(PayrollCalculationMethod::AttendanceQuantityXRate, [
        'name' => 'Pendapatan Urut Akhir',
        'sort_order' => 50,
    ]);

    Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$deduction->id.'.fixed_amount', '50000')
        ->set('payrollInputs.'.$earning->id.'.rate', '10000')
        ->call('save')
        ->assertHasNoErrors();

    expect(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->count())->toBe(2);
});

it('treats clearing the driving tariff as a safe configuration reset', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::ManualQuantityXRate);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'rate' => 5000,
        'fixed_amount' => null,
    ]);

    Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id.'.rate', '')
        ->call('save')
        ->assertHasNoErrors();

    expect(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('stores a manual quantity component using only its tariff', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::ManualQuantityXRate);

    Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id.'.rate', '7000')
        ->call('save')
        ->assertHasNoErrors();

    $configuration = EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $component->id)
        ->firstOrFail();

    expect((string) $configuration->rate)->toBe('7000.00')
        ->and($configuration->fixed_amount)->toBeNull();
});

it('makes a newly created master component immediately available to existing employees', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::FixedMonthly, ['name' => 'Komponen Baru']);

    Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->assertSee('Komponen Baru')
        ->assertSeeHtml('id="payroll-fixed-amount-'.$component->id.'"');

    expect(EmployeePayrollComponent::query()->count())->toBe(0);
});

it('hides deactivated components as inputs while retaining and restoring their stored tariff', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::FixedMonthly, ['name' => 'Tunjangan Lama']);
    $configuration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'rate' => null,
        'fixed_amount' => 450_000,
    ]);
    $actor = payroll05User();

    $component->update(['is_active' => false]);

    Livewire::actingAs($actor)
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->assertSee('Komponen Nonaktif')
        ->assertSee('Tunjangan Lama')
        ->assertSee('Rp 450.000')
        ->assertDontSeeHtml('id="payroll-fixed-amount-'.$component->id.'"');

    expect(EmployeePayrollComponent::query()->whereKey($configuration->id)->exists())->toBeTrue();

    $component->update(['is_active' => true]);

    Livewire::actingAs($actor)
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->assertSeeHtml('id="payroll-fixed-amount-'.$component->id.'"')
        ->assertSet('payrollInputs.'.$component->id.'.fixed_amount', '450000.00');
});

it('rejects saving when the master component signature changed while the form was open', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::FixedMonthly);

    $test = Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '100000');

    $component->update(['calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount]);

    $test->call('save')
        ->assertHasErrors(['payroll'])
        ->assertSee('Muat Ulang');

    expect(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('rejects a stale configuration row update from another actor', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::FixedMonthly);
    $configuration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'rate' => null,
        'fixed_amount' => 500_000,
    ]);

    $test = Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '600000');

    $configuration->timestamps = false;
    $configuration->forceFill(['fixed_amount' => 900_000, 'updated_at' => now()->addMinute()])->save();
    $configuration->timestamps = true;

    $test->call('save')
        ->assertHasErrors(['payroll'])
        ->assertSee('Muat ulang');

    expect((string) $configuration->refresh()->fixed_amount)->toBe('900000.00');
});

it('rolls back an earlier payroll configuration when a later component fails validation', function () {
    $employee = Employee::factory()->create();
    $valid = payroll05Component(PayrollCalculationMethod::FixedMonthly, ['name' => 'Valid']);
    $invalid = payroll05Component(PayrollCalculationMethod::FixedMonthly, ['name' => 'Invalid']);

    Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$valid->id.'.fixed_amount', '100000')
        ->set('payrollInputs.'.$invalid->id.'.fixed_amount', '1.000.000')
        ->call('save')
        ->assertHasErrors(['payrollInputs.'.$invalid->id.'.fixed_amount']);

    expect(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('stores a bank account with a leading zero exactly once and keeps it independent from payroll', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::FixedMonthly);
    $actor = payroll05User();

    $test = Livewire::actingAs($actor)
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('bankName', 'Bank Syariah Indonesia')
        ->set('bankAccountNumber', '00123456789')
        ->set('bankAccountHolderName', 'Pegawai Rekening')
        ->set('bankIsActive', true)
        ->call('save')
        ->assertHasNoErrors();

    $account = EmployeeBankAccount::query()->where('employee_id', $employee->id)->firstOrFail();

    expect($account->account_number)->toBe('00123456789')
        ->and($account->toArray())->not->toHaveKey('account_number')
        ->and($account->toJson())->not->toContain('00123456789')
        ->and(EmployeeBankAccount::query()->where('employee_id', $employee->id)->count())->toBe(1);

    $test->set('payrollInputs.'.$component->id.'.fixed_amount', '250000')
        ->call('save')
        ->assertHasNoErrors();

    expect($account->refresh())
        ->account_number->toBe('00123456789')
        ->bank_name->toBe('Bank Syariah Indonesia')
        ->is_active->toBeTrue();
});

it('keeps active payroll components available to old and new employees without empty configuration rows', function () {
    $oldEmployee = Employee::factory()->create();
    $fixed = payroll05Component(PayrollCalculationMethod::FixedMonthly);
    $manual = payroll05Component(PayrollCalculationMethod::ManualMonthlyAmount);
    $actor = payroll05User();

    expect(EmployeePayrollComponent::query()->count())->toBe(0);

    Livewire::actingAs($actor)
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $oldEmployee->id)
        ->assertSeeHtml('id="payroll-fixed-amount-'.$fixed->id.'"')
        ->assertSee('Dapat dikoreksi saat Fix Gaji');

    $newEmployee = Employee::factory()->create();

    Livewire::actingAs($actor)
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $newEmployee->id)
        ->assertSeeHtml('id="payroll-fixed-amount-'.$fixed->id.'"');

    expect(EmployeePayrollComponent::query()->count())->toBe(0)
        ->and($manual->is_active)->toBeTrue();
});

it('does not load the payroll panel into employee management for roles without payroll access', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::FixedMonthly);
    $adminKepegawaian = payroll05User(User::ROLE_ADMIN_KEPEGAWAIAN);

    Livewire::actingAs($adminKepegawaian)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->assertSet('isPayrollPanelOpen', false)
        ->assertDontSee('Simpan Payroll')
        ->call('saveEmployeePayroll')
        ->assertForbidden();

    expect(EmployeePayrollComponent::query()->where('payroll_component_id', $component->id)->exists())->toBeFalse();
});

it('saves payroll and bank together in one click with a single toast', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::FixedMonthly);

    $test = Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '1500000')
        ->set('bankName', 'Bank Syariah Indonesia')
        ->set('bankAccountNumber', '00123456789')
        ->set('bankAccountHolderName', 'Pegawai Rekening')
        ->set('bankIsActive', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('isPayrollPanelOpen', false)
        ->assertDispatched('annur-toast');

    expect((string) EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $component->id)
        ->value('fixed_amount'))->toBe('1500000.00')
        ->and(EmployeeBankAccount::query()->where('employee_id', $employee->id)->count())->toBe(1);
});

it('rolls back payroll changes when bank validation fails', function () {
    $employee = Employee::factory()->create();
    $component = payroll05Component(PayrollCalculationMethod::FixedMonthly);

    Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '1500000')
        ->set('bankAccountNumber', '00123456789')
        ->call('save')
        ->assertHasErrors(['bankName']);

    expect(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and(EmployeeBankAccount::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('renders a single save action inside a sticky footer', function () {
    $employee = Employee::factory()->create();
    payroll05Component(PayrollCalculationMethod::FixedMonthly);

    $html = Livewire::actingAs(payroll05User())
        ->test(PayrollEmployeeConfiguration::class)
        ->call('openPanel', $employee->id)
        ->html();

    expect($html)
        ->toContain('data-testid="save-payroll-employee"')
        ->toContain('wire:submit="save"')
        ->toContain('>Batal</button>')
        ->not->toContain('Simpan Payroll')
        ->not->toContain('Simpan Bank')
        ->not->toContain('wire:submit="savePayroll"')
        ->not->toContain('wire:submit="saveBank"');
});
