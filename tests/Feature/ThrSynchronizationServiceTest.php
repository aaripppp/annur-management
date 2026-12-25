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
use App\Services\ThrSynchronizationService;
use Livewire\Livewire;

it('synchronizes the three payroll components, preserves TTM, and recalculates the total', function () {
    [$components, $unit] = thrSyncComponents();
    $employee = thrSyncEmployee($unit);
    thrSyncConfiguration($employee, $components, [
        'GAJI_POKOK' => '1500000',
        'TUNJANGAN_JABATAN' => '250000',
    ]);
    $transaction = thrSyncTransaction($employee, $unit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '100000',
        'TUNJANGAN_MASA_KERJA' => '50000',
        'TTM' => '750000',
    ]);
    $actor = User::factory()->adminPayroll()->create();

    $result = app(ThrSynchronizationService::class)->synchronizeConfiguration($actor, 2026);

    $transaction->refresh();
    $items = $transaction->items->keyBy('component_key');

    expect($result)->toBe([
        'updated_count' => 1,
        'unchanged_count' => 0,
        'skipped_count' => 0,
    ])
        ->and($items['GAJI_POKOK']->amount)->toBe('1500000.00')
        ->and($items['TUNJANGAN_JABATAN']->amount)->toBe('250000.00')
        ->and($items['TUNJANGAN_MASA_KERJA']->amount)->toBe('0.00')
        ->and($items['TTM']->amount)->toBe('750000.00')
        ->and($transaction->total_amount)->toBe('2500000.00');

    $secondResult = app(ThrSynchronizationService::class)->synchronizeConfiguration($actor, 2026);

    expect($secondResult)->toBe([
        'updated_count' => 0,
        'unchanged_count' => 1,
        'skipped_count' => 0,
    ]);
});

it('skips incomplete THR item structures without partially updating them', function () {
    [$components, $unit] = thrSyncComponents();
    $employee = thrSyncEmployee($unit);
    thrSyncConfiguration($employee, $components, ['GAJI_POKOK' => '2000000']);
    $transaction = thrSyncTransaction($employee, $unit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '100000',
        'TTM' => '300000',
    ]);
    $transaction->items()->where('component_key', 'TTM')->delete();
    $actor = User::factory()->adminPayroll()->create();

    $result = app(ThrSynchronizationService::class)->synchronizeConfiguration($actor, 2026);

    expect($result['skipped_count'])->toBe(1)
        ->and($transaction->fresh()->items->firstWhere('component_key', 'GAJI_POKOK')->amount)->toBe('1000000.00');
});

it('synchronizes the latest active primary unit without changing THR amounts', function () {
    [$components, $oldUnit] = thrSyncComponents();
    $newUnit = SchoolUnit::factory()->create(['is_active' => true]);
    $employee = thrSyncEmployee($oldUnit);
    $transaction = thrSyncTransaction($employee, $oldUnit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '200000',
        'TUNJANGAN_MASA_KERJA' => '300000',
        'TTM' => '400000',
    ]);
    EmployeeUnit::query()->where('employee_id', $employee->id)->update([
        'effective_until' => '2026-06-30',
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $newUnit->id,
        'effective_from' => '2026-07-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    $actor = User::factory()->adminPayroll()->create();

    $result = app(ThrSynchronizationService::class)->synchronizeUnits($actor, 2026, $oldUnit->id);

    $transaction->refresh();
    expect($result['updated_count'])->toBe(1)
        ->and($transaction->primary_unit_id)->toBe($newUnit->id)
        ->and($transaction->items->keyBy('component_key')['TTM']->amount)->toBe('400000.00')
        ->and($transaction->total_amount)->toBe('1900000.00');
});

it('skips employees without an active primary unit', function () {
    [, $activeUnit] = thrSyncComponents();
    $inactiveUnit = SchoolUnit::factory()->create(['is_active' => false]);
    $noPrimaryEmployee = Employee::factory()->create(['joined_at' => '2025-01-01', 'is_active' => true]);
    $inactiveEmployee = Employee::factory()->create(['joined_at' => '2025-01-01', 'is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $inactiveEmployee->id,
        'school_unit_id' => $inactiveUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    thrSyncTransaction($noPrimaryEmployee, $activeUnit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '0',
        'TUNJANGAN_MASA_KERJA' => '0',
        'TTM' => '0',
    ]);
    thrSyncTransaction($inactiveEmployee, $inactiveUnit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '0',
        'TUNJANGAN_MASA_KERJA' => '0',
        'TTM' => '0',
    ]);
    $actor = User::factory()->adminPayroll()->create();

    $result = app(ThrSynchronizationService::class)->synchronizeUnits($actor, 2026);

    expect($result)->toBe([
        'updated_count' => 0,
        'unchanged_count' => 0,
        'skipped_count' => 2,
    ]);
});

it('enforces year, unit, and draft unpaid scope', function () {
    [$components, $unit] = thrSyncComponents();
    $otherUnit = SchoolUnit::factory()->create(['is_active' => true]);
    $employee = thrSyncEmployee($unit);
    $otherEmployee = thrSyncEmployee($otherUnit);
    thrSyncConfiguration($employee, $components, ['GAJI_POKOK' => '2500000']);
    thrSyncConfiguration($otherEmployee, $components, ['GAJI_POKOK' => '3500000']);
    $inScope = thrSyncTransaction($employee, $unit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '0',
        'TUNJANGAN_MASA_KERJA' => '0',
        'TTM' => '0',
    ]);
    $outOfUnit = thrSyncTransaction($otherEmployee, $otherUnit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '0',
        'TUNJANGAN_MASA_KERJA' => '0',
        'TTM' => '0',
    ]);
    $outOfYear = thrSyncTransaction($employee, $unit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '0',
        'TUNJANGAN_MASA_KERJA' => '0',
        'TTM' => '0',
    ], 2025);
    $finalEmployee = thrSyncEmployee($unit);
    $paidEmployee = thrSyncEmployee($unit);
    $final = thrSyncTransaction($finalEmployee, $unit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '0',
        'TUNJANGAN_MASA_KERJA' => '0',
        'TTM' => '0',
    ], 2026, PayrollStatus::Final, PayrollPaymentStatus::Unpaid);
    $paid = thrSyncTransaction($paidEmployee, $unit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '0',
        'TUNJANGAN_MASA_KERJA' => '0',
        'TTM' => '0',
    ], 2026, PayrollStatus::Draft, PayrollPaymentStatus::Paid);
    $actor = User::factory()->adminPayroll()->create();

    $result = app(ThrSynchronizationService::class)->synchronizeConfiguration($actor, 2026, $unit->id);

    expect($result['updated_count'])->toBe(1)
        ->and($result['skipped_count'])->toBe(2)
        ->and($inScope->fresh()->items->firstWhere('component_key', 'GAJI_POKOK')->amount)->toBe('2500000.00')
        ->and($outOfUnit->fresh()->items->firstWhere('component_key', 'GAJI_POKOK')->amount)->toBe('1000000.00')
        ->and($outOfYear->fresh()->items->firstWhere('component_key', 'GAJI_POKOK')->amount)->toBe('1000000.00')
        ->and($final->fresh()->items->firstWhere('component_key', 'GAJI_POKOK')->amount)->toBe('1000000.00')
        ->and($paid->fresh()->items->firstWhere('component_key', 'GAJI_POKOK')->amount)->toBe('1000000.00');
});

it('blocks synchronization when TTM changes are unsaved', function () {
    [$components, $unit] = thrSyncComponents();
    $employee = thrSyncEmployee($unit);
    $transaction = thrSyncTransaction($employee, $unit, [
        'GAJI_POKOK' => '1000000',
        'TUNJANGAN_JABATAN' => '0',
        'TUNJANGAN_MASA_KERJA' => '0',
        'TTM' => '0',
    ]);
    $actor = User::factory()->adminPayroll()->create();

    Livewire::actingAs($actor)
        ->test(ThrManagement::class)
        ->set('ttmInputs', [$transaction->id => '250000.00'])
        ->call('openConfigurationSyncConfirmation')
        ->assertSet('synchronizationConfirmation', '')
        ->call('openUnitSyncConfirmation')
        ->assertSet('synchronizationConfirmation', '');
});

/**
 * @return array<string,PayrollComponent>
 */
function thrSyncComponents(): array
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

function thrSyncEmployee(SchoolUnit $unit): Employee
{
    $employee = Employee::factory()->create([
        'joined_at' => '2025-01-01',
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
 * @param  array<string,PayrollComponent>  $components
 * @param  array<string,string>  $amounts
 */
function thrSyncConfiguration(Employee $employee, array $components, array $amounts): void
{
    foreach ($amounts as $code => $amount) {
        EmployeePayrollComponent::query()->create([
            'employee_id' => $employee->id,
            'payroll_component_id' => $components[$code]->id,
            'fixed_amount' => $amount,
        ]);
    }
}

/**
 * @param  array<string,string>  $amounts
 */
function thrSyncTransaction(
    Employee $employee,
    SchoolUnit $unit,
    array $amounts,
    int $year = 2026,
    PayrollStatus $status = PayrollStatus::Draft,
    PayrollPaymentStatus $paymentStatus = PayrollPaymentStatus::Unpaid,
): ThrTransaction {
    $total = '0.00';

    foreach ($amounts as $amount) {
        $total = bcadd($total, $amount, 2);
    }

    $transaction = ThrTransaction::query()->create([
        'employee_id' => $employee->id,
        'period_year' => $year,
        'employee_number' => $employee->employee_number,
        'employee_name' => $employee->name,
        'position' => $employee->position,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => $status,
        'payment_status' => $paymentStatus,
        'total_amount' => $total,
    ]);
    $components = PayrollComponent::query()->whereIn('code', array_keys($amounts))->get()->keyBy('code');

    foreach ($amounts as $code => $amount) {
        $transaction->items()->create([
            'payroll_component_id' => $code === 'TTM' ? null : $components[$code]->id,
            'component_key' => $code,
            'component_code' => $code === 'TTM' ? null : $code,
            'component_name' => $code,
            'sort_order' => match ($code) {
                'GAJI_POKOK' => 1,
                'TUNJANGAN_JABATAN' => 2,
                'TUNJANGAN_MASA_KERJA' => 3,
                default => 4,
            },
            'amount' => $amount,
        ]);
    }

    return $transaction;
}
