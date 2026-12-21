<?php

namespace Database\Factories;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Models\PayrollComponent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollComponent>
 */
class PayrollComponentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $calculationMethod = fake()->randomElement(PayrollCalculationMethod::cases());

        return [
            'code' => strtoupper(fake()->unique()->bothify('COMP-####')),
            'name' => fake()->unique()->words(3, true),
            'type' => fake()->randomElement(PayrollComponentType::cases()),
            'calculation_method' => $calculationMethod,
            'tu_can_input_quantity' => $calculationMethod->usesQuantity() && fake()->boolean(),
            'sort_order' => fake()->numberBetween(0, 100),
            'is_active' => true,
        ];
    }
}
