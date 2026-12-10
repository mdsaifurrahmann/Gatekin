<?php

use App\Http\Middleware\AuthenticateAgent;
use App\Models\Computer;
use App\Support\AgentSignature;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(fn () => $this->computer = Computer::factory()->create());

it('accepts a correctly signed request', function () {
    agentCall($this->computer, 'POST', route('agent.sync'), ['policy_hash' => null])->assertOk();
});

it('rejects a tampered body', function () {
    $body = ['policy_hash' => null];
    $signed = agentCall($this->computer, 'POST', route('agent.sync'), $body, ['nonce' => str_repeat('a', 24)]);
    $signed->assertOk();

    $signature = AgentSignature::sign($this->computer->secret, 'POST', '/api/agent/v1/sync', (string) time(), str_repeat('b', 24), json_encode($body));
    agentCall($this->computer, 'POST', route('agent.sync'), ['policy_hash' => 'x'], ['nonce' => str_repeat('b', 24), 'signature' => $signature])
        ->assertUnauthorized()->assertJson(['error' => 'bad_signature']);
});

it('rejects a replayed nonce', function () {
    agentCall($this->computer, 'POST', route('agent.sync'), [], ['nonce' => str_repeat('c', 24)])->assertOk();
    agentCall($this->computer, 'POST', route('agent.sync'), [], ['nonce' => str_repeat('c', 24)])
        ->assertUnauthorized()->assertJson(['error' => 'replayed_nonce']);
});

it('rejects stale timestamps', function () {
    agentCall($this->computer, 'POST', route('agent.sync'), [], ['timestamp' => time() - 3600])
        ->assertUnauthorized()->assertJson(['error' => 'clock_skew']);
});

it('rejects unknown and deleted devices', function () {
    $this->computer->delete();

    agentCall($this->computer, 'POST', route('agent.sync'), [])->assertUnauthorized()->assertJson(['error' => 'unknown_device']);
});

it('rejects requests without signature headers', function () {
    $this->postJson(route('agent.sync'))->assertUnauthorized()->assertJson(['error' => 'missing_signature']);
});

it('slows down an IP after repeated bad signatures without touching good agents', function () {
    $computer = Computer::factory()->create();

    foreach (range(1, AuthenticateAgent::MAX_FAILURES) as $_) {
        agentCall($computer, 'POST', route('agent.sync'), [], ['signature' => str_repeat('0', 64)])->assertUnauthorized();
    }
    agentCall($computer, 'POST', route('agent.sync'), [])->assertStatus(429)->assertHeader('Retry-After');

    RateLimiter::clear('agent-auth-failures:127.0.0.1');
    foreach (range(1, 5) as $_) {
        agentCall($computer, 'POST', route('agent.sync'), ['agent_version' => '0.1.0'])->assertOk();
    }
    expect(RateLimiter::attempts('agent-auth-failures:127.0.0.1'))->toBe(0);
});
