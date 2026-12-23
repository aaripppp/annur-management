<?php

use App\Enums\EmploymentType;
use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Livewire\EmployeeManagement;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use App\Models\User;
use Livewire\Livewire;

function payroll05MasterUser(string $role = User::ROLE_SUPER_ADMIN): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

function payroll05MasterComponent(PayrollCalculationMethod $method, array $overrides = []): PayrollComponent
{
    return PayrollComponent::factory()->create(array_merge([
        'type' => PayrollComponentType::Earning,
        'calculation_method' => $method,
        'tu_can_input_quantity' => false,
        'is_active' => true,
    ], $overrides));
}

it('creates an employee and its payroll and bank information inside one transaction', function () {
    $component = payroll05MasterComponent(PayrollCalculationMethod::FixedMonthly);
    $superAdmin = payroll05MasterUser();

    Livewire::actingAs($superAdmin)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->assertSet('isPayrollPanelOpen', true)
        ->set('employeeNumber', 'PEG-PAY-01')
        ->set('name', 'Pegawai Payroll Baru')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('position', 'Staf Keuangan')
        ->set('joinedAt', '2025-01-01')
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '1750000')
        ->set('bankName', 'Bank BRI')
        ->set('bankAccountNumber', '000987654321')
        ->set('bankAccountHolderName', 'Pegawai Payroll Baru')
        ->set('bankIsActive', true)
        ->call('saveEmployee')
        ->assertHasNoErrors();

    $employee = Employee::query()->where('employee_number', 'PEG-PAY-01')->firstOrFail();

    expect(EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $component->id)
        ->value('fixed_amount'))->toBe('1750000.00')
        ->and(EmployeeBankAccount::query()->where('employee_id', $employee->id)->value('account_number'))->toBe('000987654321');
});

it('still creates an employee when optional payroll and bank values are empty', function () {
    payroll05MasterComponent(PayrollCalculationMethod::FixedMonthly);
    payroll05MasterComponent(PayrollCalculationMethod::ManualMonthlyAmount);

    Livewire::actingAs(payroll05MasterUser())
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'PEG-PAY-02')
        ->set('name', 'Pegawai Tanpa Payroll')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('joinedAt', '2025-01-01')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    $employee = Employee::query()->where('employee_number', 'PEG-PAY-02')->firstOrFail();

    expect(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->count())->toBe(0)
        ->and(EmployeeBankAccount::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('rolls back employee creation when payroll configuration is invalid', function () {
    $component = payroll05MasterComponent(PayrollCalculationMethod::FixedMonthly);

    Livewire::actingAs(payroll05MasterUser())
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'PEG-PAY-03')
        ->set('name', 'Pegawai Rollback')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('joinedAt', '2025-01-01')
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '1.000.000')
        ->call('saveEmployee')
        ->assertHasErrors(['payrollInputs.'.$component->id.'.fixed_amount']);

    expect(Employee::query()->where('employee_number', 'PEG-PAY-03')->exists())->toBeFalse();
});

it('allows admin kepegawaian to manage bank details without exposing payroll configuration', function () {
    $employee = Employee::factory()->create();
    $account = EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank Lama',
        'account_number' => '000112233',
        'account_holder_name' => 'Pemilik Lama',
        'is_active' => true,
    ]);
    payroll05MasterComponent(PayrollCalculationMethod::FixedMonthly);
    $actor = payroll05MasterUser(User::ROLE_ADMIN_KEPEGAWAIAN);

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->assertSet('isPayrollPanelOpen', true)
        ->assertSet('payrollInputs', [])
        ->assertSet('bankAccountNumber', '000112233')
        ->assertDontSee('Informasi Payroll')
        ->assertSee('Rekening Bank')
        ->set('bankName', 'Bank Baru')
        ->set('bankAccountNumber', '000998877')
        ->set('bankAccountHolderName', 'Pemilik Baru')
        ->set('bankIsActive', false)
        ->call('saveEmployeeBank')
        ->assertHasNoErrors();

    expect($account->refresh())
        ->bank_name->toBe('Bank Baru')
        ->account_number->toBe('000998877')
        ->account_holder_name->toBe('Pemilik Baru')
        ->is_active->toBeFalse();

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->assertSee('Bank Baru')
        ->assertSee('000998877')
        ->assertSee('Pemilik Baru')
        ->assertDontSee('Konfigurasi Payroll');

    Livewire::actingAs(payroll05MasterUser(User::ROLE_ADMIN))
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('bankName', '')
        ->set('bankAccountNumber', '')
        ->set('bankAccountHolderName', '')
        ->call('saveEmployeeBank')
        ->assertForbidden();
});

it('clears an existing bank account from the employee bank form regardless of toggle', function (bool $isActive) {
    $employee = Employee::factory()->create();
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank Lama',
        'account_number' => '000112233',
        'account_holder_name' => 'Pemilik Lama',
        'is_active' => $isActive,
    ]);
    $actor = payroll05MasterUser();

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('bankName', '')
        ->set('bankAccountNumber', '')
        ->set('bankAccountHolderName', '')
        ->set('bankIsActive', $isActive)
        ->call('saveEmployeeBank')
        ->assertHasNoErrors();

    expect(EmployeeBankAccount::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
})->with([true, false]);

it('keeps empty bank input without an existing account as a no-op', function () {
    $employee = Employee::factory()->create();

    Livewire::actingAs(payroll05MasterUser())
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('bankName', '')
        ->set('bankAccountNumber', '')
        ->set('bankAccountHolderName', '')
        ->call('saveEmployeeBank')
        ->assertHasNoErrors();

    expect(EmployeeBankAccount::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('lets admin kepegawaian create an employee with a bank account but no payroll configuration', function () {
    $employeeNumber = 'PEG-HR-BANK-01';

    Livewire::actingAs(payroll05MasterUser(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->assertSet('isPayrollPanelOpen', true)
        ->assertSet('payrollInputs', [])
        ->set('employeeNumber', $employeeNumber)
        ->set('name', 'Pegawai Rekening HR')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('joinedAt', '2025-01-01')
        ->set('bankName', 'Bank BRI')
        ->set('bankAccountNumber', '000123456')
        ->set('bankAccountHolderName', 'Pegawai Rekening HR')
        ->set('bankIsActive', true)
        ->call('saveEmployee')
        ->assertHasNoErrors();

    $employee = Employee::query()->where('employee_number', $employeeNumber)->firstOrFail();

    expect($employee->bankAccount)
        ->bank_name->toBe('Bank BRI')
        ->account_number->toBe('000123456')
        ->and(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('saves payroll and bank from independent edit sections without changing identity', function () {
    $employee = Employee::factory()->create([
        'employee_number' => 'PEG-EDIT-01',
        'name' => 'Nama Identitas',
        'employment_type' => EmploymentType::Teacher,
        'position' => 'Guru',
    ]);
    $component = payroll05MasterComponent(PayrollCalculationMethod::AttendanceQuantityXRate);
    $superAdmin = payroll05MasterUser();

    $test = Livewire::actingAs($superAdmin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->assertSet('isPayrollPanelOpen', true)
        ->set('payrollInputs.'.$component->id.'.rate', '20000')
        ->call('saveEmployeePayroll')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', type: 'success');

    expect((string) EmployeePayrollComponent::query()
        ->where('employee_id', $employee->id)
        ->where('payroll_component_id', $component->id)
        ->value('rate'))->toBe('20000.00');

    $test->set('bankName', 'Bank Mandiri')
        ->set('bankAccountNumber', '00111222333')
        ->set('bankAccountHolderName', 'Pemilik Rekening')
        ->set('bankIsActive', true)
        ->call('saveEmployeeBank')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', type: 'success');

    $account = EmployeeBankAccount::query()->where('employee_id', $employee->id)->firstOrFail();

    expect($employee->refresh())
        ->employee_number->toBe('PEG-EDIT-01')
        ->name->toBe('Nama Identitas')
        ->employment_type->toBe(EmploymentType::Teacher)
        ->position->toBe('Guru')
        ->and($account->account_number)->toBe('00111222333')
        ->and($account->bank_name)->toBe('Bank Mandiri');
});

it('does not let payroll edits alter existing bank data or status', function () {
    $employee = Employee::factory()->create();
    $component = payroll05MasterComponent(PayrollCalculationMethod::FixedMonthly);
    $account = EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank BNI',
        'account_number' => '00044556677',
        'account_holder_name' => 'Rekening Tetap',
        'is_active' => false,
    ]);
    $superAdmin = payroll05MasterUser();

    Livewire::actingAs($superAdmin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '300000')
        ->call('saveEmployeePayroll')
        ->assertHasNoErrors();

    expect($account->refresh())
        ->bank_name->toBe('Bank BNI')
        ->account_number->toBe('00044556677')
        ->account_holder_name->toBe('Rekening Tetap')
        ->is_active->toBeFalse();
});

it('rejects stale payroll row updates inside the employee master edit section', function () {
    $employee = Employee::factory()->create();
    $component = payroll05MasterComponent(PayrollCalculationMethod::FixedMonthly);
    $configuration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'rate' => null,
        'fixed_amount' => 400_000,
    ]);

    $test = Livewire::actingAs(payroll05MasterUser())
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('payrollInputs.'.$component->id.'.fixed_amount', '500000');

    $configuration->timestamps = false;
    $configuration->forceFill(['fixed_amount' => 600_000, 'updated_at' => now()->addMinute()])->save();
    $configuration->timestamps = true;

    $test->call('saveEmployeePayroll')
        ->assertHasErrors(['payroll'])
        ->assertSee('Muat ulang');
});

it('shows payroll and bank dependency counts in the employee deletion confirmation without sensitive data', function () {
    $employee = Employee::factory()->create(['employee_number' => 'PEG-DEL-01', 'name' => 'Pegawai Hapus']);
    $component = payroll05MasterComponent(PayrollCalculationMethod::FixedMonthly);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'rate' => null,
        'fixed_amount' => 8_765_432,
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'account_number' => '0099887766',
    ]);

    Livewire::actingAs(payroll05MasterUser(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $employee->id)
        ->assertSeeHtml('data-testid="deletion-payroll-count">1<')
        ->assertSeeHtml('data-testid="deletion-bank-count">1<')
        ->assertDontSee('8.765.432')
        ->assertDontSee('0099887766');
});
