<?php

namespace Database\Factories;

use App\Models\Computer;
use App\Models\Group;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Computer> */
class ComputerFactory extends Factory
{
    public function definition(): array
    {
        $os = fake()->randomElement(['macos', 'windows']);

        return [
            'uuid' => fake()->uuid(),
            'group_id' => Group::factory(),
            'hostname' => strtoupper(fake()->bothify($os === 'macos' ? 'MBP-??##' : 'WS-??###')),
            'os' => $os,
            'os_version' => $os === 'macos' ? '15.2' : '11 24H2',
            'arch' => $os === 'macos' ? 'arm64' : 'x86_64',
            'agent_version' => '0.1.0',
            'secret' => bin2hex(random_bytes(32)),
            'logged_in_user' => fake()->userName(),
            'last_seen_at' => now(),
        ];
    }
}
