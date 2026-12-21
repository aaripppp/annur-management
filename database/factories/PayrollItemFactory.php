<?php

namespace Database\Factories;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollItem>
 */
class PayrollItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payroll_id' => Payroll::factory(),
            'payroll_component_id' => PayrollComponent::factory(),
            'component_code' => fake()->unique()->bothify('COMP-#####'),
            'component_name' => fake()->words(3, true),
            'component_type' => PayrollComponentType::Earning,
            'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
            'sort_order' => fake()->numberBetween(0, 100),
            'tu_can_input_quantity' => true,
            'quantity' => '0.00',
            'rate' => fake()->numberBetween(10_000, 500_000),
            'amount' => '0.00',
        ];
    }
}
