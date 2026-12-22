<?php

use App\Enums\PayrollCalculationMethod;
use App\Models\PayrollComponent;
use Illuminate\Database\QueryException;

it('allows Nominal Manual TU input while continuing to reject fixed monthly TU input', function () {
    $manual = PayrollComponent::factory()->create([
        'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount,
        'tu_can_input_quantity' => true,
    ]);

    expect($manual->tu_can_input_quantity)->toBeTrue()
        ->and($manual->calculation_method)->toBe(PayrollCalculationMethod::ManualMonthlyAmount);

    expect(fn () => PayrollComponent::factory()->create([
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'tu_can_input_quantity' => true,
    ]))->toThrow(QueryException::class);
});

it('preserves compatible records through constraint rollback and reapplication', function () {
    $component = PayrollComponent::factory()->create([
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'tu_can_input_quantity' => true,
    ]);
    $migration = require database_path('migrations/2026_12_22_133957_expand_payroll_components_tu_input_constraint.php');

    $migration->down();
    expect($component->fresh())->not->toBeNull();

    $migration->up();
    expect($component->fresh())->not->toBeNull();
});

it('refuses rollback when Nominal Manual TU input records would violate the old constraint', function () {
    $component = PayrollComponent::factory()->create([
        'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount,
        'tu_can_input_quantity' => true,
    ]);
    $migration = require database_path('migrations/2026_12_22_133957_expand_payroll_components_tu_input_constraint.php');

    expect(fn () => $migration->down())
        ->toThrow(RuntimeException::class, 'Rollback dibatalkan');

    expect($component->fresh())->not->toBeNull();
});
