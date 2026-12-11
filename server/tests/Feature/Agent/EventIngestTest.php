<?php

use App\Enums\PolicyEffect;
use App\Enums\ProtectionMode;
use App\Models\Computer;
use App\Models\Event;
use App\Models\Policy;
use App\Models\User;
use Illuminate\Support\Str;

it('stores events and acknowledges every uuid', function () {
    $computer = Computer::factory()->create();
    $events = [blockedEvent(), blockedEvent(['action' => 'allowed'])];

    agentCall($computer, 'POST', route('agent.events'), ['events' => $events])
        ->assertOk()->assertJson(['accepted' => array_column($events, 'uuid')]);

    expect(Event::where('computer_id', $computer->id)->count())->toBe(2);
});

it('ignores duplicates so retries are safe', function () {
    $computer = Computer::factory()->create();
    $event = blockedEvent();

    agentCall($computer, 'POST', route('agent.events'), ['events' => [$event]])->assertOk();
    agentCall($computer, 'POST', route('agent.events'), ['events' => [$event]])->assertOk();

    expect(Event::count())->toBe(1);
});

it('flags the computer on tamper events', function () {
    $computer = Computer::factory()->create();

    agentCall($computer, 'POST', route('agent.events'), ['events' => [blockedEvent(['type' => 'agent.tamper', 'action' => null, 'severity' => 'critical'])]]);

    expect($computer->fresh()->status())->toBe('tamper');
});

it('rejects malformed batches', function () {
    $computer = Computer::factory()->create();

    agentCall($computer, 'POST', route('agent.events'), ['events' => [blockedEvent(['sha256' => 'short'])]])->assertUnprocessable();
});

it('allows software learned while the computer is in installation mode', function () {
    $computer = Computer::factory()->create(['mode' => ProtectionMode::Installation, 'mode_until' => now()->addMinutes(30)]);
    $sha = str_repeat('cd', 32);
    $events = [
        blockedEvent(['action' => 'learned', 'sha256' => $sha, 'path' => 'C:\\Program Files\\Zoom\\Zoom.exe']),
        blockedEvent(['action' => 'learned', 'sha256' => $sha]),
        blockedEvent(['action' => 'blocked', 'sha256' => str_repeat('ef', 32)]),
    ];

    agentCall($computer, 'POST', route('agent.events'), ['events' => $events])->assertOk();

    $policy = Policy::sole();
    expect($policy->value)->toBe($sha)
        ->and($policy->computer_id)->toBe($computer->id)
        ->and($policy->effect)->toBe(PolicyEffect::Allow)
        ->and($policy->name)->toBe('Zoom.exe');

    $this->actingAs(User::factory()->create())
        ->get(route('computers.show', $computer))
        ->assertInertia(fn ($page) => $page
            ->has('installed', 1)
            ->where('installed.0.name', 'Zoom.exe')
            ->where('installed.0.sha256', $sha));
});

it('does not auto-allow learned software outside installation mode', function () {
    $computer = Computer::factory()->create();

    agentCall($computer, 'POST', route('agent.events'), ['events' => [blockedEvent(['action' => 'learned'])]])->assertOk();

    expect(Policy::count())->toBe(0);
});

it('accepts any short action word, such as storage read_only or elevation denied', function () {
    $computer = Computer::factory()->create();
    $event = fn (string $action) => [
        'uuid' => (string) Str::uuid(), 'type' => 'elevation', 'action' => $action, 'severity' => 'warning',
        'occurred_at' => now()->toIso8601String(),
    ];
    agentCall($computer, 'POST', route('agent.events'), ['events' => [$event('denied'), $event('read_only')]])->assertOk();
    agentCall($computer, 'POST', route('agent.events'), ['events' => [$event('Drop Table')]])->assertUnprocessable();
});
