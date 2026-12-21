<?php

namespace Database\Factories;

use App\Enums\EmploymentType;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Employee>
 */
class EmployeeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => null,
            'employee_number' => 'EMP-'.fake()->unique()->numerify('######'),
            'name' => fake()->name(),
            'employment_type' => fake()->randomElement(EmploymentType::cases()),
            'position' => fake()->jobTitle(),
            'joined_at' => fake()->dateTimeBetween('-10 years', '-1 month')->format('Y-m-d'),
            'ended_at' => null,
            'is_active' => true,
        ];
    }
}
