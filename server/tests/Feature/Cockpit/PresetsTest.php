<?php

use App\Enums\PolicyEffect;
use App\Enums\Role;
use App\Jobs\AlertTeam;
use App\Models\Computer;
use App\Models\Policy;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

it('turns a preset on and off as global deny rules', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->put(route('presets.update', 'cracks'), ['enabled' => true])->assertRedirect();

    expect(Policy::where('preset', 'cracks')->count())->toBeGreaterThan(3)
        ->and(Policy::where('preset', 'cracks')->pluck('effect')->unique()->all())->toEqual([PolicyEffect::Deny]);

    $this->get(route('policies.index'))
        ->assertInertia(fn ($page) => $page->where('presets.0.key', 'cracks')->where('presets.0.enabled', true));

    $this->put(route('presets.update', 'cracks'), ['enabled' => false]);
    expect(Policy::where('preset', 'cracks')->count())->toBe(0);
});

it('does not duplicate rules when a preset is turned on twice', function () {
    $this->actingAs(User::factory()->create());
    $this->put(route('presets.update', 'games'), ['enabled' => true]);
    $count = Policy::count();
    $this->put(route('presets.update', 'games'), ['enabled' => true]);

    expect(Policy::count())->toBe($count);
});

it('keeps presets away from auditors and unknown keys', function () {
    $this->actingAs(User::factory()->role(Role::Auditor)->create())
        ->put(route('presets.update', 'cracks'), ['enabled' => true])->assertForbidden();
    $this->actingAs(User::factory()->create())
        ->put(route('presets.update', 'nope'), ['enabled' => true])->assertNotFound();
});

it('alerts the team once an hour when a preset blocks something', function () {
    Bus::fake();
    $this->actingAs(User::factory()->create())->put(route('presets.update', 'cracks'), ['enabled' => true]);
    $rule = Policy::where('preset', 'cracks')->first();
    $computer = Computer::factory()->create(['hostname' => 'FIN-WS-014']);
    $event = fn () => [
        'uuid' => (string) Str::uuid(),
        'type' => 'execution',
        'action' => 'blocked',
        'occurred_at' => now()->toIso8601String(),
        'username' => 'maria',
        'path' => 'C:\\Users\\maria\\Downloads\\Office-Keygen.exe',
        'sha256' => str_repeat('ab', 32),
        'data' => ['rule_id' => $rule->id],
    ];

    agentCall($computer, 'POST', route('agent.events'), ['events' => [$event(), $event()]])->assertOk();
    agentCall($computer, 'POST', route('agent.events'), ['events' => [$event()]])->assertOk();

    Bus::assertDispatchedAfterResponseTimes(AlertTeam::class, 1);
    Bus::assertDispatchedAfterResponse(AlertTeam::class, fn (AlertTeam $job) => $job->title === 'Blocked on FIN-WS-014: Office-Keygen.exe'
        && str_contains($job->body, 'Cracks, keygens and activators'));
});

it('does not alert for blocks by ordinary rules', function () {
    Bus::fake();
    $rule = Policy::factory()->create();

    agentCall(Computer::factory()->create(), 'POST', route('agent.events'), ['events' => [[
        'uuid' => (string) Str::uuid(),
        'type' => 'execution',
        'action' => 'blocked',
        'occurred_at' => now()->toIso8601String(),
        'data' => ['rule_id' => $rule->id],
    ]]])->assertOk();

    Bus::assertNotDispatchedAfterResponse(AlertTeam::class);
});
