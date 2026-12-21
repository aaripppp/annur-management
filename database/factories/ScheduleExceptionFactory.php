<?php

namespace Database\Factories;

use App\Enums\ScheduleExceptionType;
use App\Models\Employee;
use App\Models\ScheduleException;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduleException>
 */
class ScheduleExceptionFactory extends Factory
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
            'work_date' => '2026-11-18',
            'exception_type' => ScheduleExceptionType::DayOff,
            'work_shift_id' => null,
            'late_tolerance_minutes' => null,
            'custom_start_time' => null,
            'custom_end_time' => null,
            'custom_ends_next_day' => null,
            'reason' => 'Penyesuaian jadwal khusus',
            'created_by' => null,
            'replaces_exception_id' => null,
            'voided_at' => null,
            'voided_by' => null,
            'void_reason' => null,
        ];
    }

    public function replaceWithShift(?WorkShift $workShift = null): static
    {
        return $this->state(fn (): array => [
            'exception_type' => ScheduleExceptionType::Replace,
            'work_shift_id' => $workShift?->id ?? WorkShift::factory(),
            'late_tolerance_minutes' => null,
            'custom_start_time' => null,
            'custom_end_time' => null,
            'custom_ends_next_day' => null,
        ]);
    }

    public function additionalCustomTime(): static
    {
        return $this->state(fn (): array => [
            'exception_type' => ScheduleExceptionType::Additional,
            'work_shift_id' => null,
            'late_tolerance_minutes' => null,
            'custom_start_time' => '07:00:00',
            'custom_end_time' => '12:00:00',
            'custom_ends_next_day' => false,
        ]);
    }
}
