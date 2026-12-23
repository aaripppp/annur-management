<?php

use App\Enums\EmployeeGender;
use App\Enums\EmploymentType;
use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Livewire\EmployeeManagement;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-12-16 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function unifiedSaveSuperAdmin(): User
{
    return User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'is_active' => true]);
}

function unifiedSavePayrollComponent(): PayrollComponent
{
    return PayrollComponent::factory()->create([
        'type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'tu_can_input_quantity' => false,
        'is_active' => true,
    ]);
}

it('updates all four employee tabs through the unified save action', function () {
    $admin = unifiedSaveSuperAdmin();
    $employee = Employee::factory()->create([
        'name' => 'Nama Lama',
        'national_id_number' => '0012345678901234',
        'gender' => EmployeeGender::Male,
    ]);
    $payrollComponent = unifiedSavePayrollComponent();
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $payrollComponent->id,
        'fixed_amount' => 500_000,
        'rate' => null,
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank Lama',
        'account_number' => '00112233',
        'account_holder_name' => 'Nama Lama',
        'is_active' => true,
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Baru')
        ->set('gender', EmployeeGender::Female->value)
        ->set('personalPhone', '081234567890')
        ->set('payrollInputs.'.$payrollComponent->id.'.fixed_amount', '750000')
        ->set('bankName', 'Bank Baru')
        ->set('bankAccountNumber', '000998877')
        ->set('bankAccountHolderName', 'Nama Pemilik Baru')
        ->set('bankIsActive', false)
        ->call('saveEmployee')
        ->assertHasNoErrors()
        ->assertSet('isEmployeeFormOpen', false);

    expect($employee->refresh())
        ->name->toBe('Nama Baru')
        ->gender->toBe(EmployeeGender::Female)
        ->personal_phone->toBe('081234567890')
        ->and(EmployeePayrollComponent::query()
            ->where('employee_id', $employee->id)
            ->where('payroll_component_id', $payrollComponent->id)
            ->value('fixed_amount'))->toBe('750000.00');

    $bankAccount = EmployeeBankAccount::query()->where('employee_id', $employee->id)->firstOrFail();

    expect($bankAccount)
        ->bank_name->toBe('Bank Baru')
        ->account_number->toBe('000998877')
        ->account_holder_name->toBe('Nama Pemilik Baru')
        ->is_active->toBeFalse();
});

it('creates employee biodata payroll and bank through one save action', function () {
    $admin = unifiedSaveSuperAdmin();
    $payrollComponent = unifiedSavePayrollComponent();

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'UNIFIED-NEW-01')
        ->set('name', 'Pegawai Unified Baru')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('joinedAt', '2026-01-01')
        ->set('nationalIdNumber', '0098765432101234')
        ->set('payrollInputs.'.$payrollComponent->id.'.fixed_amount', '625000.50')
        ->set('bankName', 'Bank BRI')
        ->set('bankAccountNumber', '0001234567')
        ->set('bankAccountHolderName', 'Pegawai Unified Baru')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    $employee = Employee::query()->where('employee_number', 'UNIFIED-NEW-01')->firstOrFail();

    expect($employee->national_id_number)->toBe('0098765432101234')
        ->and(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->value('fixed_amount'))->toBe('625000.50')
        ->and(EmployeeBankAccount::query()->where('employee_id', $employee->id)->value('account_number'))->toBe('0001234567');
});

it('rolls back core and payroll changes when bank validation fails', function () {
    $admin = unifiedSaveSuperAdmin();
    $employee = Employee::factory()->create(['name' => 'Nama Tetap']);
    $payrollComponent = unifiedSavePayrollComponent();
    $configuration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $payrollComponent->id,
        'fixed_amount' => 500_000,
        'rate' => null,
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Tidak Boleh Tersimpan')
        ->set('payrollInputs.'.$payrollComponent->id.'.fixed_amount', '900000')
        ->set('bankName', 'Bank Tidak Lengkap')
        ->set('bankAccountNumber', '')
        ->set('bankAccountHolderName', '')
        ->call('saveEmployee')
        ->assertHasErrors(['bankAccountNumber', 'bankAccountHolderName'])
        ->assertDispatched('employee-form-errors', tab: 'bank')
        ->assertSet('isEmployeeFormOpen', true)
        ->assertSet('name', 'Nama Tidak Boleh Tersimpan');

    expect($employee->refresh()->name)->toBe('Nama Tetap')
        ->and($configuration->refresh()->fixed_amount)->toBe('500000.00')
        ->and(EmployeeBankAccount::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('rolls back core and bank changes when payroll validation fails', function () {
    $admin = unifiedSaveSuperAdmin();
    $employee = Employee::factory()->create(['name' => 'Nama Tetap']);
    $payrollComponent = unifiedSavePayrollComponent();
    $bankAccount = EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank Tetap',
        'account_number' => '00112233',
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Tidak Tersimpan')
        ->set('payrollInputs.'.$payrollComponent->id.'.fixed_amount', '1.000.000')
        ->set('bankName', 'Bank Berubah')
        ->call('saveEmployee')
        ->assertHasErrors(['payrollInputs.'.$payrollComponent->id.'.fixed_amount'])
        ->assertDispatched('employee-form-errors', tab: 'payroll');

    expect($employee->refresh()->name)->toBe('Nama Tetap')
        ->and($bankAccount->refresh()->bank_name)->toBe('Bank Tetap')
        ->and(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('rolls back every section when an exception occurs during bank persistence', function () {
    $admin = unifiedSaveSuperAdmin();
    $payrollComponent = unifiedSavePayrollComponent();
    $eventName = 'eloquent.creating: '.EmployeeBankAccount::class;
    Event::listen($eventName, function (): void {
        throw new RuntimeException('Simulasi kegagalan bank unified save.');
    });

    try {
        expect(fn () => Livewire::actingAs($admin)
            ->test(EmployeeManagement::class)
            ->call('openCreate')
            ->set('employeeNumber', 'UNIFIED-ROLLBACK-01')
            ->set('name', 'Pegawai Rollback')
            ->set('employmentType', EmploymentType::Staff->value)
            ->set('joinedAt', '2026-01-01')
            ->set('payrollInputs.'.$payrollComponent->id.'.fixed_amount', '500000')
            ->set('bankName', 'Bank Error')
            ->set('bankAccountNumber', '00112233')
            ->set('bankAccountHolderName', 'Pegawai Rollback')
            ->call('saveEmployee'))
            ->toThrow(RuntimeException::class, 'Simulasi kegagalan bank unified save.');
    } finally {
        Event::forget($eventName);
    }

    expect(Employee::query()->where('employee_number', 'UNIFIED-ROLLBACK-01')->exists())->toBeFalse()
        ->and(EmployeePayrollComponent::query()->exists())->toBeFalse()
        ->and(EmployeeBankAccount::query()->exists())->toBeFalse();
});

it('does not rewrite unchanged employee payroll or encrypted bank values', function () {
    $admin = unifiedSaveSuperAdmin();
    $employee = Employee::factory()->create([
        'national_id_number' => '0012345678901234',
        'personal_phone' => '081234567890',
    ]);
    $payrollComponent = unifiedSavePayrollComponent();
    $configuration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $payrollComponent->id,
        'fixed_amount' => 500_000,
        'rate' => null,
    ]);
    $bankAccount = EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank BNI',
        'account_number' => '0011223344',
        'account_holder_name' => 'Nama Pemilik',
        'is_active' => true,
    ]);
    $employeeRawBefore = DB::table('employees')->where('id', $employee->id)->firstOrFail();
    $payrollRawBefore = DB::table('employee_payroll_components')->where('id', $configuration->id)->firstOrFail();
    $bankRawBefore = DB::table('employee_bank_accounts')->where('id', $bankAccount->id)->firstOrFail();
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id);

    Date::setTestNow('2026-12-16 08:05:00');
    $component->call('saveEmployee')->assertHasNoErrors();

    $employeeRawAfter = DB::table('employees')->where('id', $employee->id)->firstOrFail();
    $payrollRawAfter = DB::table('employee_payroll_components')->where('id', $configuration->id)->firstOrFail();
    $bankRawAfter = DB::table('employee_bank_accounts')->where('id', $bankAccount->id)->firstOrFail();

    expect($employeeRawAfter->updated_at)->toBe($employeeRawBefore->updated_at)
        ->and($payrollRawAfter->updated_at)->toBe($payrollRawBefore->updated_at)
        ->and($bankRawAfter->updated_at)->toBe($bankRawBefore->updated_at)
        ->and($employeeRawAfter->national_id_number)->toBe($employeeRawBefore->national_id_number)
        ->and($employeeRawAfter->personal_phone)->toBe($employeeRawBefore->personal_phone)
        ->and($bankRawAfter->account_number)->toBe($bankRawBefore->account_number)
        ->and($bankRawAfter->account_holder_name)->toBe($bankRawBefore->account_holder_name);
});

it('allows bank updates but rejects payroll payload manipulation by admin kepegawaian', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN_KEPEGAWAIAN, 'is_active' => true]);
    $employee = Employee::factory()->create(['name' => 'Nama Aman']);
    $payrollComponent = unifiedSavePayrollComponent();
    $configuration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $payrollComponent->id,
        'fixed_amount' => 500_000,
        'rate' => null,
    ]);
    $bankAccount = EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'account_number' => '00112233',
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('bankName', 'Bank Diizinkan')
        ->set('bankAccountNumber', '00998877')
        ->set('bankAccountHolderName', 'Pemilik Diizinkan')
        ->set('bankIsActive', false)
        ->call('saveEmployee')
        ->assertHasNoErrors();

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Manipulasi')
        ->set('payrollInputs', [
            $payrollComponent->id => ['rate' => '', 'fixed_amount' => '900000'],
        ])
        ->set('bankName', 'Bank Tidak Tersimpan')
        ->call('saveEmployee')
        ->assertForbidden();

    expect($employee->refresh()->name)->toBe('Nama Aman')
        ->and($configuration->refresh()->fixed_amount)->toBe('500000.00')
        ->and($bankAccount->refresh()->bank_name)->toBe('Bank Diizinkan')
        ->and($bankAccount->account_number)->toBe('00998877')
        ->and($bankAccount->is_active)->toBeFalse();
});

it('checks payroll concurrency inside unified save before overwriting data', function () {
    $admin = unifiedSaveSuperAdmin();
    $employee = Employee::factory()->create(['name' => 'Nama Aman']);
    $payrollComponent = unifiedSavePayrollComponent();
    $configuration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $payrollComponent->id,
        'fixed_amount' => 500_000,
        'rate' => null,
    ]);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Form Lama')
        ->set('payrollInputs.'.$payrollComponent->id.'.fixed_amount', '600000');

    $configuration->timestamps = false;
    $configuration->forceFill(['fixed_amount' => 700_000, 'updated_at' => now()->addMinute()])->save();
    $configuration->timestamps = true;

    $component->call('saveEmployee')
        ->assertHasErrors(['payroll'])
        ->assertDispatched('employee-form-errors', tab: 'payroll');

    expect($employee->refresh()->name)->toBe('Nama Aman')
        ->and($configuration->refresh()->fixed_amount)->toBe('700000.00');
});

it('rolls back all other sections when duplicate NIK is rejected', function () {
    $admin = unifiedSaveSuperAdmin();
    Employee::factory()->create(['national_id_number' => '0012345678901234']);
    $employee = Employee::factory()->create(['name' => 'Nama Tetap']);
    $payrollComponent = unifiedSavePayrollComponent();
    $configuration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $payrollComponent->id,
        'fixed_amount' => 500_000,
        'rate' => null,
    ]);
    $bankAccount = EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank Tetap',
        'account_number' => '00112233',
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Tidak Tersimpan')
        ->set('nationalIdNumber', '0012345678901234')
        ->set('payrollInputs.'.$payrollComponent->id.'.fixed_amount', '900000')
        ->set('bankName', 'Bank Tidak Tersimpan')
        ->call('saveEmployee')
        ->assertHasErrors(['nationalIdNumber'])
        ->assertDispatched('employee-form-errors', tab: 'biodata');

    expect($employee->refresh()->name)->toBe('Nama Tetap')
        ->and($configuration->refresh()->fixed_amount)->toBe('500000.00')
        ->and($bankAccount->refresh()->bank_name)->toBe('Bank Tetap');
});

it('checks bank concurrency inside unified save before overwriting data', function () {
    $admin = unifiedSaveSuperAdmin();
    $employee = Employee::factory()->create(['name' => 'Nama Aman']);
    $bankAccount = EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank Awal',
        'account_number' => '00112233',
    ]);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Form Lama')
        ->set('bankName', '')
        ->set('bankAccountNumber', '')
        ->set('bankAccountHolderName', '');

    $bankAccount->timestamps = false;
    $bankAccount->forceFill(['bank_name' => 'Bank Pengguna Lain', 'updated_at' => now()->addMinute()])->save();
    $bankAccount->timestamps = true;

    $component->call('saveEmployee')
        ->assertHasErrors(['bank'])
        ->assertDispatched('employee-form-errors', tab: 'bank');

    expect($employee->refresh()->name)->toBe('Nama Aman')
        ->and($bankAccount->refresh()->bank_name)->toBe('Bank Pengguna Lain');
});

it('keeps unified save SELECT queries bounded for each change scope', function (string $scope) {
    $admin = unifiedSaveSuperAdmin();
    $employee = Employee::factory()->create([
        'name' => 'Nama Awal',
        'national_id_number' => '0012345678901234',
        'personal_phone' => '081111111111',
    ]);
    $payrollComponent = unifiedSavePayrollComponent();
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $payrollComponent->id,
        'fixed_amount' => 500_000,
        'rate' => null,
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank Awal',
        'account_number' => '00112233',
        'account_holder_name' => 'Nama Pemilik',
        'is_active' => true,
    ]);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id);

    if (in_array($scope, ['data', 'all'], true)) {
        $component->set('name', 'Nama Berubah');
    }
    if (in_array($scope, ['biodata', 'all'], true)) {
        $component->set('personalPhone', '082222222222');
    }
    if (in_array($scope, ['payroll', 'all'], true)) {
        $component->set('payrollInputs.'.$payrollComponent->id.'.fixed_amount', '750000');
    }
    if (in_array($scope, ['bank', 'all'], true)) {
        $component->set('bankName', 'Bank Berubah');
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    $component->call('saveEmployee')->assertHasNoErrors();

    $selectCount = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select'))
        ->count();
    DB::disableQueryLog();

    expect($selectCount)->toBe(match ($scope) {
        'data' => 18,
        'biodata', 'unchanged' => 18,
        'payroll' => 22,
        'bank' => 20,
        'all' => 24,
    });
})->with(['data', 'biodata', 'payroll', 'bank', 'all', 'unchanged']);

it('dispatches one success toast after unified employee update', function () {
    $employee = Employee::factory()->create(['name' => 'Nama Lama']);

    Livewire::actingAs(unifiedSaveSuperAdmin())
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Baru')
        ->call('saveEmployee')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', message: 'Data pegawai berhasil diperbarui.', type: 'success');
});

it('flashes one success message after unified employee create redirects', function () {
    Livewire::actingAs(unifiedSaveSuperAdmin())
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'TOAST-CREATE-01')
        ->set('name', 'Pegawai Toast')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('joinedAt', '2026-01-01')
        ->call('saveEmployee')
        ->assertHasNoErrors()
        ->assertRedirect(route('employees.index'));

    expect(session('success'))->toBeIn([
        'Data pegawai berhasil ditambahkan.',
        'Data pegawai dan akun login berhasil ditambahkan.',
    ]);
});

it('does not dispatch success toast when unified save fails validation', function () {
    $employee = Employee::factory()->create(['name' => 'Nama Tetap']);

    Livewire::actingAs(unifiedSaveSuperAdmin())
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', '')
        ->call('saveEmployee')
        ->assertHasErrors(['name'])
        ->assertNotDispatched('annur-toast');
});

it('does not dispatch success toast when unified save rolls back', function () {
    $admin = unifiedSaveSuperAdmin();
    $employee = Employee::factory()->create(['name' => 'Nama Tetap']);
    $payrollComponent = unifiedSavePayrollComponent();
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $payrollComponent->id,
        'fixed_amount' => 500_000,
        'rate' => null,
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Tidak Tersimpan')
        ->set('bankName', 'Bank Tidak Lengkap')
        ->set('bankAccountNumber', '')
        ->set('bankAccountHolderName', '')
        ->call('saveEmployee')
        ->assertHasErrors(['bankAccountNumber'])
        ->assertNotDispatched('annur-toast');
});

it('shows only the unified save button inside the employee modal', function () {
    $employee = Employee::factory()->create();

    Livewire::actingAs(unifiedSaveSuperAdmin())
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->assertSee('Simpan Data Pegawai')
        ->assertDontSee('Simpan Payroll')
        ->assertDontSee('Simpan Bank')
        ->assertDontSeeHtml('wire:click="saveEmployeePayroll"')
        ->assertDontSeeHtml('wire:click="saveEmployeeBank"');
});
