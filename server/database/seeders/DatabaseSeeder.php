<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        User::factory()->role(Role::Owner)->create([
            'name' => 'IT Owner',
            'email' => 'owner@gatekin.test',
        ]);

        $this->call(DemoSeeder::class);
    }
}
