<?php

namespace Database\Factories;

use App\Models\Computer;
use App\Models\Event;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Event> */
class EventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => fake()->uuid(),
            'computer_id' => Computer::factory(),
            'type' => 'execution',
            'action' => fake()->randomElement(['allowed', 'blocked']),
            'severity' => 'info',
            'occurred_at' => now()->subMinutes(fake()->numberBetween(1, 600)),
            'username' => fake()->userName(),
            'path' => '/Applications/'.fake()->word().'.app/Contents/MacOS/'.fake()->word(),
            'sha256' => hash('sha256', fake()->uuid()),
        ];
    }
}
