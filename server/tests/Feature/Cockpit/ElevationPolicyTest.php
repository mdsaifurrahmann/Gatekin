<?php

use App\Enums\PolicyEffect;
use App\Models\Computer;
use App\Models\Policy;
use App\Models\User;

function elevateRule(array $overrides = []): array
{
    return [
        'name' => 'Disk tool as admin', 'scope' => 'global', 'matcher' => 'sha256',
        'value' => str_repeat('ab', 32), 'effect' => 'elevate', 'expires_at' => now()->addDays(7)->toDateTimeString(),
        ...$overrides,
    ];
}

it('requires a time limit of at most 30 days and an exact file or publisher', function () {
    $this->actingAs(User::factory()->create());

    $this->post(route('policies.store'), elevateRule(['expires_at' => null]))->assertSessionHasErrors('expires_at');
    $this->post(route('policies.store'), elevateRule(['expires_at' => now()->addDays(31)->toDateTimeString()]))->assertSessionHasErrors('expires_at');
    $this->post(route('policies.store'), elevateRule(['matcher' => 'path', 'value' => '/usr/local/bin/*']))->assertSessionHasErrors('matcher');
    expect(Policy::count())->toBe(0);

    $this->post(route('policies.store'), elevateRule())->assertSessionHasNoErrors();
    expect(Policy::sole()->effect)->toBe(PolicyEffect::Elevate);
});

it('sends elevate rules to agents with their expiry', function () {
    $this->actingAs(User::factory()->create())->post(route('policies.store'), elevateRule());
    $computer = Computer::factory()->create();

    $rule = collect(decodeBundle(agentCall($computer, 'POST', route('agent.sync'), [])->json('policy'))['rules'])->firstWhere('effect', 'elevate');
    expect($rule)->not->toBeNull()->and($rule['expires_at'])->not->toBeNull();
});

it('keeps elevate out of web rules', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('web.rules.store'), ['domain' => 'example.com', 'effect' => 'elevate'])
        ->assertSessionHasErrors('effect');
});
