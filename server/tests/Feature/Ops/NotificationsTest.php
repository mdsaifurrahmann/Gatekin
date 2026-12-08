<?php

use App\Enums\Role;
use App\Events\ApprovalRequested;
use App\Jobs\NotifyApprovers;
use App\Models\ApprovalRequest;
use App\Models\PushSubscription;
use App\Models\User;
use App\Notifications\ApprovalRequestedNotification;
use App\Notifications\Channels\WebPushChannel;
use App\Notifications\TestPushNotification;
use App\Support\PushSender;
use App\Support\TeamWebhooks;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;

function subscribe(User $user, string $endpoint = 'https://push.example.test/abc'): PushSubscription
{
    return PushSubscription::create([
        'user_id' => $user->id,
        'endpoint' => $endpoint,
        'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
        'public_key' => 'BPublicKey',
        'auth_token' => 'authToken',
    ]);
}

it('queues approver notifications after the agent gets its response', function () {
    Bus::fake();
    $request = ApprovalRequest::factory()->create();

    ApprovalRequested::dispatch($request);

    Bus::assertDispatchedAfterResponse(NotifyApprovers::class, fn ($job) => $job->request->is($request));
});

it('notifies verified users who can approve, by their chosen channels', function () {
    Notification::fake();
    $owner = User::factory()->role(Role::Owner)->create();
    $approver = User::factory()->role(Role::Approver)->create(['notify_email' => false]);
    $auditor = User::factory()->role(Role::Auditor)->create();
    $unverified = User::factory()->role(Role::Admin)->unverified()->create();
    subscribe($approver);

    (new NotifyApprovers(ApprovalRequest::factory()->create()))->handle(app(TeamWebhooks::class));

    Notification::assertSentTo($owner, ApprovalRequestedNotification::class, fn ($n, array $channels) => $channels === ['mail']);
    Notification::assertSentTo($approver, ApprovalRequestedNotification::class, fn ($n, array $channels) => $channels === [WebPushChannel::class]);
    Notification::assertNotSentTo([$auditor, $unverified], ApprovalRequestedNotification::class);
});

it('writes a clear email with a link to the request', function () {
    $request = ApprovalRequest::factory()->create(['file_name' => 'Figma.app', 'username' => 'maria', 'reason' => 'Client designs']);
    $mail = (new ApprovalRequestedNotification($request))->toMail(User::factory()->create());

    expect($mail->subject)->toBe("Approval needed: Figma.app on {$request->computer->hostname}")
        ->and($mail->actionUrl)->toBe(route('requests.index', ['selected' => $request->id]))
        ->and(implode(' ', $mail->introLines))->toContain('maria asked to run Figma.app')->toContain('Client designs');
});

it('sends push payloads and drops subscriptions the browser revoked', function () {
    $user = User::factory()->create();
    $live = subscribe($user, 'https://push.example.test/live');
    $gone = subscribe($user, 'https://push.example.test/gone');
    $sent = [];

    $this->mock(PushSender::class, function ($mock) use (&$sent) {
        $mock->shouldReceive('send')->twice()->andReturnUsing(function (PushSubscription $s, array $payload) use (&$sent) {
            $sent[] = $payload['title'];

            return $s->endpoint !== 'https://push.example.test/gone';
        });
    });

    $user->notifyNow(new TestPushNotification);

    expect($sent)->toBe(['Gatekin notifications work', 'Gatekin notifications work'])
        ->and($live->fresh())->not->toBeNull()
        ->and($gone->fresh())->toBeNull();
});

it('lets a user manage notification settings and browser subscriptions', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('notifications.edit'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('settings/notifications')->where('notifyEmail', true)->where('push.devices', 0));

    $this->patch(route('notifications.update'), ['notify_email' => false])->assertRedirect();
    expect($user->fresh()->notify_email)->toBeFalse();

    $payload = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/xyz', 'keys' => ['p256dh' => 'BKey', 'auth' => 'secret'], 'content_encoding' => 'aes128gcm'];
    $this->post(route('notifications.subscribe'), $payload)->assertRedirect();
    $this->post(route('notifications.subscribe'), $payload)->assertRedirect();
    expect($user->pushSubscriptions()->count())->toBe(1);

    $this->delete(route('notifications.unsubscribe'), ['endpoint' => $payload['endpoint']])->assertRedirect();
    expect($user->pushSubscriptions()->count())->toBe(0);
});

it('rejects push endpoints that are not https', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('notifications.subscribe'), ['endpoint' => 'http://evil.test/x', 'keys' => ['p256dh' => 'a', 'auth' => 'b']])
        ->assertSessionHasErrors('endpoint');
});

it('uses a vapid subject that push services accept', function () {
    expect(config('gatekin.vapid.subject'))->toMatch('/^(https:\/\/|mailto:)/');
});
