<?php

namespace Database\Factories;

use App\Enums\AttendanceGroupDateRuleType;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\SchoolUnit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceGroupDateRule>
 */
class AttendanceGroupDateRuleFactory extends Factory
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
            'school_unit_id' => null,
            'work_date' => now()->toDateString(),
            'rule_type' => AttendanceGroupDateRuleType::Holiday,
            'work_shift_id' => null,
            'late_tolerance_minutes' => null,
            'reason' => 'Libur bersama.',
            'created_by' => User::factory(),
        ];
    }

    public function forUnit(?SchoolUnit $schoolUnit = null): static
    {
        return $this->state(fn (): array => [
            'school_unit_id' => $schoolUnit?->id ?? SchoolUnit::factory(),
        ]);
    }
}
