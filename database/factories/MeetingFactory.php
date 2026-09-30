<?php

namespace Database\Factories;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Meeting>
 */
class MeetingFactory extends Factory
{
    protected $model = Meeting::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'title' => fake()->sentence(4),
            'meeting_date' => fake()->date(),
            'location' => fake()->randomElement(['Zoom', 'Ruang Rapat 1', 'Kantor Pusat']),
            'leader' => fake()->name(),
            'notetaker' => fake()->name(),
            'participants' => fake()->name().', '.fake()->name().', '.fake()->name(),
            'agenda' => fake()->paragraph(),
            'start_time' => '09.00',
            'end_time' => '10.15',
            'duration' => '1 jam 15 menit',
            'transcript' => fake()->paragraph(),
            'status' => 'draft',
        ];
    }
}
