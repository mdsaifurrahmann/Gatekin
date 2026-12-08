<?php

use App\Enums\PolicyEffect;
use App\Enums\PolicyScope;
use App\Enums\ProtectionMode;
use App\Enums\RequestStatus;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use App\Models\Group;
use App\Models\Policy;
use App\Support\PolicySigner;

function decodeBundle(array $policy): array
{
    $payload = base64_decode($policy['payload']);
    $valid = sodium_crypto_sign_verify_detached(base64_decode($policy['signature']), $payload, app(PolicySigner::class)->publicKey());
    expect($valid)->toBeTrue()->and(hash('sha256', $payload))->toBe($policy['hash']);

    return json_decode($payload, true);
}

it('records the heartbeat and returns a signed bundle', function () {
    $computer = Computer::factory()->create(['last_seen_at' => now()->subHour()]);

    $response = agentCall($computer, 'POST', route('agent.sync'), [
        'agent_version' => '0.2.0', 'mode' => 'secure', 'logged_in_user' => 'maria', 'policy_hash' => null,
    ])->assertOk();

    $bundle = decodeBundle($response->json('policy'));
    expect($bundle)->toMatchArray(['v' => 1, 'computer' => $computer->uuid, 'mode' => 'secure'])
        ->and($computer->fresh())
        ->agent_version->toBe('0.2.0')
        ->logged_in_user->toBe('maria')
        ->last_seen_at->toBeGreaterThan(now()->subMinute());
});

it('omits the bundle when the agent already has it', function () {
    $computer = Computer::factory()->create();
    $hash = agentCall($computer, 'POST', route('agent.sync'), [])->json('policy_hash');

    agentCall($computer, 'POST', route('agent.sync'), ['policy_hash' => $hash])
        ->assertOk()->assertJson(['policy' => null, 'policy_hash' => $hash]);
});

it('includes only active rules that apply, most specific first', function () {
    $computer = Computer::factory()->create();
    $other = Computer::factory()->create();

    $global = Policy::factory()->create(['scope' => PolicyScope::Global]);
    $group = Policy::factory()->create(['scope' => PolicyScope::Group, 'group_id' => $computer->group_id, 'effect' => PolicyEffect::Deny]);
    $mine = Policy::factory()->create(['scope' => PolicyScope::Computer, 'computer_id' => $computer->id]);
    Policy::factory()->create(['scope' => PolicyScope::Computer, 'computer_id' => $other->id]);
    Policy::factory()->create(['scope' => PolicyScope::Group, 'group_id' => $other->group_id]);
    Policy::factory()->create(['expires_at' => now()->subMinute()]);

    $bundle = decodeBundle(agentCall($computer, 'POST', route('agent.sync'), [])->json('policy'));

    expect(array_column($bundle['rules'], 'id'))->toBe([$mine->id, $group->id, $global->id]);
});

it('resolves the effective mode from computer override and group', function () {
    $group = Group::factory()->create(['mode' => ProtectionMode::Learning, 'learning_until' => now()->subDay()]);
    $computer = Computer::factory()->for($group)->create();
    expect($computer->effectiveMode())->toBe(ProtectionMode::Secure);

    $computer->update(['mode' => ProtectionMode::Installation, 'mode_until' => now()->addMinutes(30)]);
    expect($computer->fresh()->effectiveMode())->toBe(ProtectionMode::Installation);

    $computer->update(['mode_until' => now()->subMinute()]);
    expect($computer->fresh()->effectiveMode())->toBe(ProtectionMode::Secure);
});

it('returns decisions for the requests the agent is waiting on', function () {
    $computer = Computer::factory()->create();
    $approved = ApprovalRequest::factory()->for($computer)->create(['status' => RequestStatus::Approved, 'decision_note' => 'Enjoy']);
    $pending = ApprovalRequest::factory()->for($computer)->create();
    $foreign = ApprovalRequest::factory()->create(['status' => RequestStatus::Rejected]);

    agentCall($computer, 'POST', route('agent.sync'), ['requests' => [$approved->uuid, $pending->uuid, $foreign->uuid]])
        ->assertOk()
        ->assertJsonPath('requests', [['id' => $approved->uuid, 'status' => 'approved', 'note' => 'Enjoy']]);
});

it('switches to fast polling while a request is fresh', function () {
    $computer = Computer::factory()->create(['fast_poll_until' => now()->addMinutes(5)]);

    agentCall($computer, 'POST', route('agent.sync'), [])->assertJson(['poll_interval' => config('gatekin.fast_poll_interval')]);
});
