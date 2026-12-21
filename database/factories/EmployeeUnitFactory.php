<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeUnit>
 */
class EmployeeUnitFactory extends Factory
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
            'school_unit_id' => SchoolUnit::factory(),
            'effective_from' => fake()->dateTimeBetween('-2 years', '-1 month')->format('Y-m-d'),
            'effective_until' => null,
            'is_primary' => false,
        ];
    }
}
