<?php

namespace Database\Factories;

use App\Models\Subject;
use App\Models\Tour;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tour>
 */
class TourFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'held_on' => fake()->unique()->dateTimeBetween('2027-01-01', '2028-01-01')->format('Y-m-d'),
            'subject_id' => Subject::firstOrFail()->id,
        ];
    }
}
