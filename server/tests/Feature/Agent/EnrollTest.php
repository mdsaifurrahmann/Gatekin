<?php

use App\Models\Computer;
use App\Models\EnrollmentToken;
use App\Models\Group;

function enrollPayload(string $token): array
{
    return ['token' => $token, 'hostname' => 'MBP-FIN01', 'os' => 'macos', 'os_version' => '15.2', 'arch' => 'arm64', 'agent_version' => '0.1.0'];
}

it('enrolls a computer into the token group and returns credentials once', function () {
    [$token, $plain] = EnrollmentToken::issue(Group::factory()->create());

    $response = $this->postJson(route('agent.enroll'), enrollPayload($plain))
        ->assertCreated()
        ->assertJsonStructure(['device_id', 'device_secret', 'public_key', 'poll_interval']);

    $computer = Computer::firstWhere('uuid', $response->json('device_id'));
    expect($computer->group_id)->toBe($token->group_id)
        ->and($computer->secret)->toBe($response->json('device_secret'))
        ->and(strlen(base64_decode($response->json('public_key'))))->toBe(SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)
        ->and($token->fresh()->uses)->toBe(1);
});

it('rejects unusable tokens', function (array $state) {
    [$token, $plain] = EnrollmentToken::issue(Group::factory()->create(), $state);

    $this->postJson(route('agent.enroll'), enrollPayload($plain))->assertForbidden()->assertJson(['error' => 'invalid_token']);
    expect(Computer::count())->toBe(0);
})->with([
    'revoked' => [['revoked_at' => now()->subMinute()]],
    'expired' => [['expires_at' => now()->subMinute()]],
    'exhausted' => [['max_uses' => 1, 'uses' => 1]],
]);

it('rejects an unknown token', function () {
    $this->postJson(route('agent.enroll'), enrollPayload('gk_nope'))->assertForbidden();
});

it('validates the operating system', function () {
    [, $plain] = EnrollmentToken::issue(Group::factory()->create());

    $this->postJson(route('agent.enroll'), [...enrollPayload($plain), 'os' => 'linux'])->assertUnprocessable();
});
