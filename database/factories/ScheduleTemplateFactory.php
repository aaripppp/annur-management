<?php

namespace Database\Factories;

use App\Enums\EmploymentType;
use App\Models\ScheduleTemplate;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduleTemplate>
 */
class ScheduleTemplateFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(3, true),
            'school_unit_id' => null,
            'employment_type' => fake()->optional()->randomElement(EmploymentType::cases()),
            'position_hint' => fake()->optional()->jobTitle(),
            'is_active' => true,
            'created_by' => null,
            'updated_by' => null,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    public function withWeek(): static
    {
        return $this->afterCreating(function (ScheduleTemplate $template): void {
            $shift = WorkShift::factory()->create();

            foreach (range(1, 7) as $weekday) {
                $template->days()->create([
                    'weekday' => $weekday,
                    'is_working_day' => $weekday <= 5,
                    'school_unit_id' => null,
                    'work_shift_id' => $weekday <= 5 ? $shift->id : null,
                ]);
            }
        });
    }
}
