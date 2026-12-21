<?php

namespace Database\Factories;

use App\Enums\PayrollCalculationMethod;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeePayrollComponent>
 */
class EmployeePayrollComponentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'payroll_component_id' => PayrollComponent::factory()->state([
                'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
            ]),
            'rate' => fake()->numberBetween(10_000, 500_000),
            'fixed_amount' => null,
        ];
    }
}
