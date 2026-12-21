<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<EmployeeWorkSchedule>
 */
class EmployeeWorkScheduleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory()->state(['joined_at' => '2025-01-01']),
            'school_unit_id' => null,
            'weekday' => fake()->numberBetween(1, 7),
            'is_working_day' => true,
            'work_shift_id' => WorkShift::factory(),
            'late_tolerance_minutes' => null,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'revision_key' => (string) Str::uuid(),
            'change_reason' => 'Penetapan jadwal kerja',
            'created_by' => null,
            'ended_by' => null,
            'cancelled_at' => null,
            'cancelled_by' => null,
            'cancellation_reason' => null,
        ];
    }

    public function nonWorkingDay(): static
    {
        return $this->state(fn (): array => [
            'is_working_day' => false,
            'work_shift_id' => null,
            'late_tolerance_minutes' => null,
        ]);
    }
}
