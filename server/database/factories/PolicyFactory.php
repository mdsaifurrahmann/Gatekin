<?php

namespace Database\Factories;

use App\Enums\PolicyEffect;
use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use App\Models\Policy;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Policy> */
class PolicyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->randomElement(['Google Chrome', 'Slack', 'Zoom', 'Visual Studio Code', '1Password']),
            'scope' => PolicyScope::Global,
            'matcher' => PolicyMatcher::Sha256,
            'value' => hash('sha256', fake()->uuid()),
            'effect' => PolicyEffect::Allow,
            'priority' => 100,
        ];
    }
}
