<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('creates the payroll foundation tables while keeping payroll optional for employees', function () {
    expect(Schema::hasColumns('payroll_components', [
        'code',
        'name',
        'type',
        'calculation_method',
        'tu_can_input_quantity',
        'sort_order',
        'is_active',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('employee_payroll_components', [
            'employee_id',
            'payroll_component_id',
            'rate',
            'fixed_amount',
        ]))->toBeTrue()
        ->and(Schema::hasColumn('employee_payroll_components', 'default_quantity'))->toBeFalse()
        ->and(Schema::hasColumn('employee_payroll_components', 'effective_from'))->toBeFalse()
        ->and(Schema::hasColumn('employee_payroll_components', 'effective_until'))->toBeFalse()
        ->and(Schema::hasColumns('employee_bank_accounts', [
            'employee_id',
            'bank_name',
            'account_number',
            'account_holder_name',
            'is_active',
        ]))->toBeTrue();

    $employee = Employee::factory()->create();

    expect($employee->payrollComponents)->toBeEmpty()
        ->and($employee->bankAccount)->toBeNull();
});

it('exposes payroll component and bank relationships with typed casts', function () {
    $employee = Employee::factory()->create();
    $component = PayrollComponent::factory()->create([
        'type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'tu_can_input_quantity' => true,
    ]);
    $configuration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'rate' => 75_000,
    ]);
    $bankAccount = EmployeeBankAccount::factory()->create(['employee_id' => $employee->id]);

    expect($component->type)->toBe(PayrollComponentType::Earning)
        ->and($component->calculation_method)->toBe(PayrollCalculationMethod::ManualQuantityXRate)
        ->and($component->tu_can_input_quantity)->toBeTrue()
        ->and($employee->refresh()->payrollComponents->first()->is($configuration))->toBeTrue()
        ->and($employee->bankAccount->is($bankAccount))->toBeTrue()
        ->and($configuration->employee->is($employee))->toBeTrue()
        ->and($configuration->payrollComponent->is($component))->toBeTrue()
        ->and($component->employeeConfigurations->first()->is($configuration))->toBeTrue()
        ->and($configuration->rate)->toBe('75000.00');
});

it('enforces unique payroll component codes', function () {
    PayrollComponent::factory()->create(['code' => 'TRANSPORT-01']);

    expect(fn () => PayrollComponent::factory()->create(['code' => 'TRANSPORT-01']))
        ->toThrow(QueryException::class);
});

it('allows TU quantity input only for quantity based calculation methods', function () {
    PayrollComponent::factory()->create([
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'tu_can_input_quantity' => true,
    ]);

    expect(fn () => PayrollComponent::factory()->create([
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'tu_can_input_quantity' => true,
    ]))->toThrow(QueryException::class);
});

it('allows only one bank account record per employee', function () {
    $account = EmployeeBankAccount::factory()->create();

    expect(fn () => EmployeeBankAccount::factory()->create([
        'employee_id' => $account->employee_id,
    ]))->toThrow(QueryException::class);
});

it('enforces payroll foreign keys and restrictive deletes', function () {
    $configuration = EmployeePayrollComponent::factory()->create();
    $bankAccount = EmployeeBankAccount::factory()->create();

    expect(fn () => EmployeePayrollComponent::factory()->create([
        'employee_id' => 999_999_999,
    ]))->toThrow(QueryException::class)
        ->and(fn () => $configuration->employee()->firstOrFail()->delete())->toThrow(QueryException::class)
        ->and(fn () => $configuration->payrollComponent()->firstOrFail()->delete())->toThrow(QueryException::class)
        ->and(fn () => $bankAccount->employee()->firstOrFail()->delete())->toThrow(QueryException::class);

    expect(EmployeePayrollComponent::query()->whereKey($configuration->id)->exists())->toBeTrue()
        ->and(EmployeeBankAccount::query()->whereKey($bankAccount->id)->exists())->toBeTrue();
});

it('enforces one configuration per employee and payroll component', function () {
    $configuration = EmployeePayrollComponent::factory()->create();

    expect(fn () => EmployeePayrollComponent::factory()->create([
        'employee_id' => $configuration->employee_id,
        'payroll_component_id' => $configuration->payroll_component_id,
    ]))->toThrow(QueryException::class);

    expect(EmployeePayrollComponent::query()
        ->where('employee_id', $configuration->employee_id)
        ->where('payroll_component_id', $configuration->payroll_component_id)
        ->count())->toBe(1);
});

it('rejects negative employee payroll values', function (string $column) {
    expect(fn () => EmployeePayrollComponent::factory()->create([
        $column => -0.01,
    ]))->toThrow(QueryException::class);
})->with([
    'rate' => 'rate',
    'fixed amount' => 'fixed_amount',
]);

it('encrypts bank account data and hides it from default serialization', function () {
    $account = EmployeeBankAccount::factory()->create([
        'account_number' => '001234567890',
        'account_holder_name' => 'NUR AINI',
    ]);
    $stored = DB::table('employee_bank_accounts')->where('id', $account->id)->firstOrFail();
    $freshAccount = $account->fresh();

    expect($stored->account_number)->not->toBe('001234567890')
        ->and($stored->account_holder_name)->not->toBe('NUR AINI')
        ->and($freshAccount?->account_number)->toBe('001234567890')
        ->and($freshAccount?->account_holder_name)->toBe('NUR AINI')
        ->and($freshAccount?->toArray())->not->toHaveKeys(['account_number', 'account_holder_name']);
});
