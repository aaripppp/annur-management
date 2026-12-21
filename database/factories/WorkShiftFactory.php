<?php

namespace Database\Factories;

use App\Models\SchoolUnit;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkShift>
 */
class WorkShiftFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_unit_id' => null,
            'code' => 'SHIFT-'.fake()->unique()->numerify('####'),
            'name' => fake()->randomElement(['Reguler', 'Pagi', 'Siang', 'Malam']),
            'start_time' => '07:00:00',
            'end_time' => '16:00:00',
            'ends_next_day' => false,
            'late_tolerance_minutes' => 15,
            'is_active' => true,
            'created_by' => null,
        ];
    }

    public function forUnit(?SchoolUnit $schoolUnit = null): static
    {
        return $this->state(fn (): array => [
            'school_unit_id' => $schoolUnit?->id ?? SchoolUnit::factory(),
        ]);
    }

    public function overnight(): static
    {
        return $this->state(fn (): array => [
            'start_time' => '19:00:00',
            'end_time' => '07:00:00',
            'ends_next_day' => true,
        ]);
    }
}
