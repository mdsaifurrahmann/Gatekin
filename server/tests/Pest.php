<?php

use App\Models\Computer;
use App\Support\AgentSignature;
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
