<?php

namespace Database\Factories;

use App\Enums\RequestStatus;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ApprovalRequest> */
class ApprovalRequestFactory extends Factory
{
    public function definition(): array
    {
        $file = fake()->randomElement(['Figma.app', 'Notion Setup.exe', 'Spotify.app', 'OBS-Studio-Installer.exe', 'Discord.app']);

        return [
            'uuid' => fake()->uuid(),
            'computer_id' => Computer::factory(),
            'username' => fake()->userName(),
            'file_name' => $file,
            'path' => '/Users/'.fake()->userName().'/Downloads/'.$file,
            'sha256' => hash('sha256', fake()->uuid()),
            'publisher' => fake()->randomElement([null, 'Figma, Inc.', 'Notion Labs, Inc.']),
            'reason' => fake()->sentence(),
            'status' => RequestStatus::Pending,
        ];
    }
}
