<?php

namespace Database\Factories;

use App\Models\ScheduleTemplate;
use App\Models\ScheduleTemplateDay;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduleTemplateDay>
 */
class ScheduleTemplateDayFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'schedule_template_id' => ScheduleTemplate::factory(),
            'weekday' => fake()->numberBetween(1, 7),
            'is_working_day' => true,
            'school_unit_id' => null,
            'work_shift_id' => WorkShift::factory(),
        ];
    }

    public function nonWorkingDay(): static
    {
        return $this->state(fn (): array => [
            'is_working_day' => false,
            'work_shift_id' => null,
        ]);
    }
}
