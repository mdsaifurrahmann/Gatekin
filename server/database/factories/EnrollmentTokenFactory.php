<?php

namespace Database\Factories;

use App\Models\EnrollmentToken;
use App\Models\Group;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EnrollmentToken> */
class EnrollmentTokenFactory extends Factory
{
    public function definition(): array
    {
        $plain = 'gk_'.fake()->regexify('[A-Za-z0-9]{40}');

        return [
            'group_id' => Group::factory(),
            'name' => 'Default',
            'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 10),
        ];
    }
}
