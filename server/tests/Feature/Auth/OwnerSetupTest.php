<?php

use App\Enums\Role;
use App\Models\User;

it('makes the first registered user a verified owner', function () {
    $this->post(route('register.store'), [
        'name' => 'IT Lead', 'email' => 'lead@example.com', 'password' => 'password', 'password_confirmation' => 'password',
    ])->assertRedirect();

    expect(User::sole())->role->toBe(Role::Owner)->email_verified_at->not->toBeNull();
});

it('closes registration once an owner exists', function () {
    User::factory()->create();

    $this->get(route('register'))->assertRedirect(route('login'));
    $this->post(route('register.store'), [
        'name' => 'Intruder', 'email' => 'x@example.com', 'password' => 'password', 'password_confirmation' => 'password',
    ])->assertRedirect(route('login'));

    expect(User::count())->toBe(1);
});
