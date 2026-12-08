<?php

use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use App\Models\Event;
use App\Models\User;
use App\Notifications\WeeklyDigestNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

it('emails a weekly summary to approvers who want email', function () {
    Notification::fake();
    $owner = User::factory()->role(Role::Owner)->create();
    $muted = User::factory()->role(Role::Approver)->create(['notify_email' => false]);
    $auditor = User::factory()->role(Role::Auditor)->create();
    $computer = Computer::factory()->create(['hostname' => 'mac-01', 'tamper_detected_at' => now()]);
    Computer::factory()->create(['hostname' => 'win-07', 'last_seen_at' => now()->subDays(3)]);

    foreach ([1, 2, 3] as $i) {
        Event::create(['uuid' => (string) Str::uuid(), 'computer_id' => $computer->id, 'type' => 'process.exec', 'action' => 'blocked', 'occurred_at' => now()->subDays($i), 'path' => '/Users/m/Downloads/keygen.app']);
    }
    Event::create(['uuid' => (string) Str::uuid(), 'computer_id' => $computer->id, 'type' => 'process.exec', 'action' => 'blocked', 'occurred_at' => now()->subDays(10), 'path' => '/old']);
    ApprovalRequest::factory()->create(['status' => RequestStatus::Approved, 'decided_at' => now()->subDay()]);
    ApprovalRequest::factory()->create();

    $this->artisan('gatekin:digest')->assertSuccessful();

    Notification::assertSentTo($owner, WeeklyDigestNotification::class, function (WeeklyDigestNotification $n) {
        expect($n->stats)->toMatchArray(['blocked' => 3, 'approved' => 1, 'pending' => 1, 'tamper' => ['mac-01']])
            ->and($n->stats['offline'])->toContain('win-07')
            ->and($n->stats['top'])->toBe([['name' => 'keygen.app', 'total' => 3]]);

        return true;
    });
    Notification::assertNotSentTo([$muted, $auditor], WeeklyDigestNotification::class);
});

it('writes a readable email that points to waiting requests', function () {
    $mail = (new WeeklyDigestNotification(['blocked' => 4, 'approved' => 1, 'rejected' => 0, 'pending' => 2, 'tamper' => [], 'offline' => [], 'top' => [['name' => 'steam.exe', 'total' => 4]]]))
        ->toMail(User::factory()->create());

    expect($mail->subject)->toBe('Gatekin weekly: 4 blocked, 2 waiting')
        ->and($mail->actionUrl)->toBe(route('requests.index'))
        ->and(implode(' ', $mail->introLines))->toContain('Most blocked: steam.exe (4)');
});

it('is scheduled every Monday morning', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'gatekin:digest'));

    expect($event?->expression)->toBe('0 8 * * 1');
});
