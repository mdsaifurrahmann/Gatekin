<?php

use App\Models\Computer;
use App\Support\AgentSignature;
use App\Support\PolicySigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/** @param array<string, mixed>|null $body */
function agentCall(Computer $computer, string $method, string $uri, ?array $body = null, array $overrides = []): TestResponse
{
    $content = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);
    $timestamp = (string) ($overrides['timestamp'] ?? time());
    $nonce = $overrides['nonce'] ?? Str::random(24);
    $path = (string) parse_url($uri, PHP_URL_PATH);
    $signature = $overrides['signature'] ?? AgentSignature::sign($computer->secret, $method, $path, $timestamp, $nonce, $content);

    return test()->call($method, $uri, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_GATEKIN_DEVICE' => $computer->uuid,
        'HTTP_X_GATEKIN_TIMESTAMP' => $timestamp,
        'HTTP_X_GATEKIN_NONCE' => $nonce,
        'HTTP_X_GATEKIN_SIGNATURE' => $signature,
    ], $content);
}

function decodeBundle(array $policy): array
{
    $payload = base64_decode($policy['payload']);
    $valid = sodium_crypto_sign_verify_detached(base64_decode($policy['signature']), $payload, app(PolicySigner::class)->publicKey());
    expect($valid)->toBeTrue()->and(hash('sha256', $payload))->toBe($policy['hash']);

    return json_decode($payload, true);
}

function blockedEvent(array $overrides = []): array
{
    return [
        'uuid' => (string) Str::uuid(),
        'type' => 'execution',
        'action' => 'blocked',
        'occurred_at' => now()->toIso8601String(),
        'username' => 'maria',
        'path' => 'C:\\Users\\maria\\Downloads\\game-crack.exe',
        'sha256' => str_repeat('ab', 32),
        ...$overrides,
    ];
}
