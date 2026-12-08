<?php

use App\Enums\Role;
use App\Jobs\AlertTeam;
use App\Jobs\NotifyApprovers;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use App\Models\Event;
use App\Models\User;
use App\Notifications\TeamAlertNotification;
use App\Support\TeamWebhooks;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

it('alerts the team once when an agent reports tampering', function () {
    Bus::fake();
    $computer = Computer::factory()->create();
    $event = fn () => ['uuid' => (string) Str::uuid(), 'type' => 'agent.tamper', 'severity' => 'critical', 'occurred_at' => now()->toIso8601String(), 'data' => ['reason' => 'watchdog was stopped']];

    agentCall($computer, 'POST', route('agent.events'), ['events' => [$event()]])->assertOk();
    agentCall($computer, 'POST', route('agent.events'), ['events' => [$event()]])->assertOk();

    expect($computer->fresh()->status())->toBe('tamper');
    Bus::assertDispatchedAfterResponseTimes(AlertTeam::class, 1);
    Bus::assertDispatchedAfterResponse(AlertTeam::class, fn (AlertTeam $job) => str_contains($job->body, 'watchdog was stopped')
        && $job->title === "Tamper alert: {$computer->hostname}");
});

it('flags a computer that does not apply the policy it was sent', function () {
    Bus::fake();
    $computer = Computer::factory()->create();

    $hash = agentCall($computer, 'POST', route('agent.sync'), ['policy_hash' => null])->json('policy_hash');
    expect($computer->fresh()->status())->not->toBe('tamper');

    agentCall($computer, 'POST', route('agent.sync'), ['policy_hash' => str_repeat('a', 64)])->assertOk();

    expect($computer->fresh()->status())->toBe('tamper')
        ->and(Event::where('type', 'policy.mismatch')->first()->data)->toBe(['expected' => $hash, 'reported' => str_repeat('a', 64)]);
    Bus::assertDispatchedAfterResponse(AlertTeam::class);
});

it('does not flag an agent that applied the policy or is catching up to a new one', function () {
    Bus::fake();
    $computer = Computer::factory()->create();

    $hash = agentCall($computer, 'POST', route('agent.sync'), [])->json('policy_hash');
    agentCall($computer, 'POST', route('agent.sync'), ['policy_hash' => $hash])->assertOk();
    $computer->group->update(['mode' => 'monitor']);
    agentCall($computer, 'POST', route('agent.sync'), ['policy_hash' => $hash])->assertOk();

    expect($computer->fresh()->status())->not->toBe('tamper');
    Bus::assertNotDispatchedAfterResponse(AlertTeam::class);
});

it('sends team alerts by mail, push and every configured chat webhook', function () {
    Notification::fake();
    Http::fake();
    config(['gatekin.webhooks' => [
        'slack_url' => 'https://hooks.slack.test/x',
        'telegram_bot_token' => 'BOT',
        'telegram_chat_id' => '42',
        'url' => 'https://hooks.example.test/gatekin',
    ]]);
    $owner = User::factory()->role(Role::Owner)->create();
    $auditor = User::factory()->role(Role::Auditor)->create();

    (new AlertTeam('Tamper alert: mac-01', 'Watchdog stopped', 'https://gatekin.test/computers/1', 'tamper-1'))->handle(app(TeamWebhooks::class));

    Notification::assertSentTo($owner, TeamAlertNotification::class);
    Notification::assertNotSentTo($auditor, TeamAlertNotification::class);
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://hooks.slack.test/x' && str_contains($r['text'], 'Watchdog stopped'));
    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.telegram.org/botBOT/sendMessage' && $r['chat_id'] === '42');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://hooks.example.test/gatekin' && $r['title'] === 'Tamper alert: mac-01');
});

it('stays quiet when no webhooks are configured', function () {
    Http::fake();
    config(['gatekin.webhooks' => ['slack_url' => null, 'telegram_bot_token' => null, 'telegram_chat_id' => null, 'url' => null]]);

    $hooks = app(TeamWebhooks::class);
    $hooks->send('t', 'b', 'u');

    expect($hooks->isConfigured())->toBeFalse();
    Http::assertNothingSent();
});

it('posts new approval requests to team chat', function () {
    Notification::fake();
    Http::fake();
    config(['gatekin.webhooks.slack_url' => 'https://hooks.slack.test/x']);
    $request = ApprovalRequest::factory()->create(['file_name' => 'Figma.app']);

    (new NotifyApprovers($request))->handle(app(TeamWebhooks::class));

    Http::assertSent(fn (Request $r) => str_contains($r['text'], 'Approval needed: Figma.app'));
});
