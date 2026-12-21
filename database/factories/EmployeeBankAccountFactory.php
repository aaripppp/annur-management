<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeBankAccount>
 */
class EmployeeBankAccountFactory extends Factory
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
            'bank_name' => fake()->randomElement(['Bank Syariah Indonesia', 'Bank Mandiri', 'Bank BRI']),
            'account_number' => '0'.fake()->numerify('###########'),
            'account_holder_name' => fake()->name(),
            'is_active' => true,
        ];
    }
}
