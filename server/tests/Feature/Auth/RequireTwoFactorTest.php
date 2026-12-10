<?php

use App\Models\Computer;
use App\Models\User;

beforeEach(fn () => config(['gatekin.require_two_factor' => true]));

it('sends users without two-factor to security settings', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('security.edit'));
    $this->get(route('computers.index'))->assertRedirect(route('security.edit'));
});

it('still lets them reach security, profile and sign out', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))->assertOk();
    $this->get(route('profile.edit'))->assertOk();
    $this->post(route('logout'))->assertRedirect();
});

it('lets users with confirmed two-factor through', function () {
    $user = User::factory()->create(['two_factor_confirmed_at' => now()]);

    $this->actingAs($user)->get(route('dashboard'))->assertOk();
});

it('can be turned off', function () {
    config(['gatekin.require_two_factor' => false]);

    $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk();
});

it('never blocks the agent API', function () {
    $computer = Computer::factory()->create();

    agentCall($computer, 'POST', route('agent.sync'), ['agent_version' => '0.1.0'])->assertOk();
});
