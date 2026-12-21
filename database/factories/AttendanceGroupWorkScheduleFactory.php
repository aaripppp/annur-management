<?php

namespace Database\Factories;

use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\User;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceGroupWorkSchedule>
 */
class AttendanceGroupWorkScheduleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'attendance_group_id' => AttendanceGroup::factory(),
            'weekday' => fake()->numberBetween(1, 7),
            'is_working_day' => true,
            'work_shift_id' => WorkShift::factory(),
            'late_tolerance_minutes' => 10,
            'effective_from' => now()->toDateString(),
            'effective_until' => null,
            'revision_key' => fake()->uuid(),
            'change_reason' => 'Pengaturan jam kerja kelompok.',
            'created_by' => User::factory(),
        ];
    }
}
