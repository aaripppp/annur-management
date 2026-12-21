<?php

namespace Database\Factories;

use App\Models\SchoolUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolUnit>
 */
class SchoolUnitFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'UNIT-'.fake()->unique()->numerify('####'),
            'name' => fake()->unique()->company(),
            'is_active' => true,
        ];
    }
}
