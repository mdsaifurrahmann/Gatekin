<?php

namespace Database\Factories;

use App\Enums\ProtectionMode;
use App\Models\Group;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Group> */
class GroupFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->randomElement(['Finance', 'Design', 'Support', 'Sales', 'Engineering', 'Operations', 'HR', 'Marketing']).' '.fake()->unique()->numberBetween(1, 9999),
            'description' => null,
            'mode' => ProtectionMode::Secure,
        ];
    }

    public function learning(): static
    {
        return $this->state(['mode' => ProtectionMode::Learning, 'learning_until' => now()->addDays(7)]);
    }
}
