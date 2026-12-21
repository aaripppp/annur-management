<?php

namespace Database\Factories;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\SchoolUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payroll>
 */
class PayrollFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $year = fake()->numberBetween(2025, 2030);
        $month = fake()->numberBetween(1, 12);
        $endDate = now()->setDate($year, $month, 25)->startOfDay();

        return [
            'employee_id' => Employee::factory(),
            'period_year' => $year,
            'period_month' => $month,
            'period_start_date' => $endDate->copy()->subMonthNoOverflow()->day(26),
            'period_end_date' => $endDate,
            'employee_number' => fake()->unique()->numerify('PAY-########'),
            'employee_name' => fake()->name(),
            'position' => fake()->optional()->jobTitle(),
            'employee_joined_at' => fake()->optional()->date(),
            'primary_unit_id' => SchoolUnit::factory(),
            'primary_unit_code' => fake()->unique()->bothify('UNIT-###??'),
            'primary_unit_name' => fake()->company(),
            'status' => PayrollStatus::Draft,
            'payment_status' => PayrollPaymentStatus::Unpaid,
            'total_earnings' => 0,
            'total_deductions' => 0,
            'net_amount' => 0,
            'bank_name' => null,
            'bank_account_number' => null,
            'bank_account_holder_name' => null,
            'bank_snapshot_at' => null,
            'finalized_at' => null,
            'finalized_by' => null,
            'paid_at' => null,
            'paid_by' => null,
            'published_at' => null,
            'published_by' => null,
        ];
    }
}
