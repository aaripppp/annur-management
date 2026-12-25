<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Livewire\ThrManagement;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\EmployeeUnit;
use App\Models\PayrollComponent;
use App\Models\SchoolUnit;
use App\Models\ThrTransaction;
use App\Models\User;
use App\Services\ThrGenerationService;
use App\Services\ThrTtmInputService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-24 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('generates four THR items from payroll configuration and defaults missing configuration to zero', function () {
    [$components, $unit] = thrGenerationComponents();
    $configuredEmployee = thrGenerationEmployee($unit);
    $emptyEmployee = thrGenerationEmployee($unit);
    configureThrComponents($configuredEmployee, $components, [
        'GAJI_POKOK' => '2500000',
        'TUNJANGAN_JABATAN' => '500000',
    ]);
    $actor = User::factory()->adminPayroll()->create();

    $result = app(ThrGenerationService::class)->generate($actor, 2026);

    expect($result['created_count'])->toBe(2);

    $transaction = ThrTransaction::query()->where('employee_id', $configuredEmployee->id)->firstOrFail();
    $items = $transaction->items->keyBy('component_key');

    expect($items)->toHaveCount(4)
        ->and($items['GAJI_POKOK']->amount)->toBe('2500000.00')
        ->and($items['TUNJANGAN_JABATAN']->amount)->toBe('500000.00')
        ->and($items['TUNJANGAN_MASA_KERJA']->amount)->toBe('0.00')
        ->and($items['TTM']->amount)->toBe('0.00')
        ->and($items['TTM']->payroll_component_id)->toBeNull()
        ->and($transaction->total_amount)->toBe('3000000.00')
        ->and(ThrTransaction::query()->where('employee_id', $emptyEmployee->id)->exists())->toBeTrue();
});

it('does not overwrite an existing THR transaction or TTM on regeneration', function () {
    [$components, $unit] = thrGenerationComponents();
    $employee = thrGenerationEmployee($unit);
    configureThrComponents($employee, $components, ['GAJI_POKOK' => '1000000']);
    $actor = User::factory()->adminPayroll()->create();
    $service = app(ThrGenerationService::class);

    $service->generate($actor, 2026);
    $transaction = ThrTransaction::query()->where('employee_id', $employee->id)->firstOrFail();
    $transaction->items()->where('component_key', 'TTM')->update(['amount' => '750000.00']);
    $transaction->update(['total_amount' => '1750000.00']);
    $service->generate($actor, 2026);

    expect(ThrTransaction::query()->where('employee_id', $employee->id)->count())->toBe(1)
        ->and($transaction->fresh()->items->firstWhere('component_key', 'TTM')->amount)->toBe('750000.00')
        ->and($transaction->fresh()->total_amount)->toBe('1750000.00');
});

it('limits generation to the selected primary unit', function () {
    [$components, $firstUnit] = thrGenerationComponents();
    $secondUnit = SchoolUnit::factory()->create(['is_active' => true]);
    $firstEmployee = thrGenerationEmployee($firstUnit);
    $secondEmployee = thrGenerationEmployee($secondUnit);
    $actor = User::factory()->adminPayroll()->create();

    $result = app(ThrGenerationService::class)->generate($actor, 2026, $firstUnit->id);

    expect($result['created_count'])->toBe(1)
        ->and(ThrTransaction::query()->where('employee_id', $firstEmployee->id)->exists())->toBeTrue()
        ->and(ThrTransaction::query()->where('employee_id', $secondEmployee->id)->exists())->toBeFalse();
});

it('saves TTM and recalculates the total atomically', function () {
    [$components, $unit] = thrGenerationComponents();
    $employee = thrGenerationEmployee($unit);
    configureThrComponents($employee, $components, ['GAJI_POKOK' => '1000000']);
    $actor = User::factory()->adminPayroll()->create();
    app(ThrGenerationService::class)->generate($actor, 2026);
    $transaction = ThrTransaction::query()->where('employee_id', $employee->id)->firstOrFail();
    $inputService = app(ThrTtmInputService::class);

    $result = $inputService->save($actor, [[
        'transaction_id' => $transaction->id,
        'component_key' => 'TTM',
        'amount' => '250000.50',
        'version' => $inputService->versionToken($transaction, $transaction->items),
    ]]);

    expect($result['changed_count'])->toBe(1)
        ->and($transaction->fresh()->items->firstWhere('component_key', 'TTM')->amount)->toBe('250000.50')
        ->and($transaction->fresh()->total_amount)->toBe('1250000.50');
});

it('rejects negative TTM and manipulation of derived components', function () {
    $transaction = thrGeneratedTransaction();
    $actor = User::factory()->adminPayroll()->create();
    $service = app(ThrTtmInputService::class);
    $version = $service->versionToken($transaction, $transaction->items);

    expect(fn () => $service->save($actor, [[
        'transaction_id' => $transaction->id,
        'component_key' => 'TTM',
        'amount' => '-1',
        'version' => $version,
    ]]))->toThrow(ValidationException::class)
        ->and(fn () => $service->save($actor, [[
            'transaction_id' => $transaction->id,
            'component_key' => 'GAJI_POKOK',
            'amount' => '1',
            'version' => $version,
        ]]))->toThrow(ValidationException::class);
});

it('rejects TTM changes for final or paid transactions', function () {
    $transaction = thrGeneratedTransaction();
    $transaction->update([
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
    ]);
    $actor = User::factory()->adminPayroll()->create();
    $service = app(ThrTtmInputService::class);

    expect(fn () => $service->save($actor, [[
        'transaction_id' => $transaction->id,
        'component_key' => 'TTM',
        'amount' => '1',
        'version' => $service->versionToken($transaction, $transaction->items),
    ]]))->toThrow(ValidationException::class);
});

it('rejects stale TTM updates and unauthorized roles', function () {
    $transaction = thrGeneratedTransaction();
    $service = app(ThrTtmInputService::class);
    $version = $service->versionToken($transaction, $transaction->items);
    $transaction->items()->where('component_key', 'TTM')->update([
        'updated_at' => CarbonImmutable::now()->addSecond(),
    ]);
    $payrollAdmin = User::factory()->adminPayroll()->create();

    expect(fn () => $service->save($payrollAdmin, [[
        'transaction_id' => $transaction->id,
        'component_key' => 'TTM',
        'amount' => '1',
        'version' => $version,
    ]]))->toThrow(ValidationException::class)
        ->and(fn () => $service->save(User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]), []))->toThrow(AuthorizationException::class);
});

it('renders THR management with generated transactions and all four items', function () {
    $transaction = thrGeneratedTransaction();
    $actor = User::factory()->adminPayroll()->create();

    Livewire::actingAs($actor)
        ->test(ThrManagement::class)
        ->assertOk()
        ->assertSee($transaction->employee_name)
        ->assertSee('TTM');
});

/**
 * @return array{0:array<string,PayrollComponent>,1:SchoolUnit}
 */
function thrGenerationComponents(): array
{
    $definitions = [
        'GAJI_POKOK' => 'Gaji Pokok',
        'TUNJANGAN_JABATAN' => 'Tunjangan Jabatan',
        'TUNJANGAN_MASA_KERJA' => 'Tunjangan Masa Kerja',
    ];
    $components = [];

    foreach ($definitions as $code => $name) {
        $components[$code] = PayrollComponent::factory()->create([
            'code' => $code,
            'name' => $name,
            'type' => PayrollComponentType::Earning,
            'calculation_method' => PayrollCalculationMethod::FixedMonthly,
            'tu_can_input_quantity' => false,
            'is_active' => true,
        ]);
    }

    return [$components, SchoolUnit::factory()->create(['is_active' => true])];
}

function thrGenerationEmployee(SchoolUnit $unit): Employee
{
    $employee = Employee::factory()->create([
        'joined_at' => '2026-01-01',
        'is_active' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);

    return $employee;
}

/**
 * @param  array<string,string>  $amounts
 * @param  array<string,PayrollComponent>  $components
 */
function configureThrComponents(Employee $employee, array $components, array $amounts): void
{
    foreach ($amounts as $code => $amount) {
        EmployeePayrollComponent::query()->create([
            'employee_id' => $employee->id,
            'payroll_component_id' => $components[$code]->id,
            'fixed_amount' => $amount,
        ]);
    }
}

function thrGeneratedTransaction(): ThrTransaction
{
    [$components, $unit] = thrGenerationComponents();
    $employee = thrGenerationEmployee($unit);
    configureThrComponents($employee, $components, ['GAJI_POKOK' => '1000000']);
    $actor = User::factory()->adminPayroll()->create();
    app(ThrGenerationService::class)->generate($actor, 2026);

    return ThrTransaction::query()->where('employee_id', $employee->id)->firstOrFail();
}
