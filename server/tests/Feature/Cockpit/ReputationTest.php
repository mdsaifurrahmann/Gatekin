<?php

use App\Jobs\CheckReputation;
use App\Models\ApprovalRequest;
use App\Models\HashReputation;
use App\Models\User;
use Illuminate\Support\Facades\Http;

it('stores VirusTotal stats and shows them on the request', function () {
    config(['gatekin.virustotal_key' => 'test-key']);
    $request = ApprovalRequest::factory()->create();
    Http::fake(['www.virustotal.com/*' => Http::response(['data' => ['attributes' => [
        'last_analysis_stats' => ['malicious' => 12, 'suspicious' => 1, 'harmless' => 0, 'undetected' => 57],
        'popular_threat_classification' => ['suggested_threat_label' => 'hacktool.kms'],
    ]]])]);

    (new CheckReputation($request->sha256))->handle();

    Http::assertSent(fn ($r) => $r->hasHeader('x-apikey', 'test-key') && str_ends_with($r->url(), $request->sha256));
    $this->actingAs(User::factory()->create())
        ->get(route('requests.index'))
        ->assertInertia(fn ($page) => $page
            ->where('requests.0.reputation.malicious', 12)
            ->where('requests.0.reputation.engines', 70)
            ->where('requests.0.reputation.label', 'hacktool.kms'));
});

it('records unknown files and skips fresh lookups', function () {
    config(['gatekin.virustotal_key' => 'test-key']);
    Http::fake(['*' => Http::response([], 404)]);
    $sha = str_repeat('ab', 32);

    (new CheckReputation($sha))->handle();
    (new CheckReputation($sha))->handle();

    expect(HashReputation::find($sha)->found)->toBeFalse();
    Http::assertSentCount(1);
});

it('does nothing without a key', function () {
    Http::fake();

    (new CheckReputation(str_repeat('ab', 32)))->handle();

    Http::assertNothingSent();
    expect(HashReputation::count())->toBe(0);
});
