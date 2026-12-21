<?php

namespace Database\Factories;

use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceGroup>
 */
class AttendanceGroupFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => 'GROUP-'.fake()->unique()->numerify('####'),
            'name' => fake()->unique()->words(2, true),
            'schedule_mode' => fake()->randomElement(AttendanceScheduleMode::cases()),
            'is_attendance_required' => true,
            'is_active' => true,
        ];
    }

    public function shift(): static
    {
        return $this->state(fn (array $attributes): array => [
            'schedule_mode' => AttendanceScheduleMode::Shift,
        ]);
    }

    public function nonAttendance(): static
    {
        return $this->state(fn (array $attributes): array => [
            'schedule_mode' => AttendanceScheduleMode::Regular,
            'is_attendance_required' => false,
        ]);
    }
}
