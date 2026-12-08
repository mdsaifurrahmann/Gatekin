<?php

namespace App\Jobs;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\TeamAlertNotification;
use App\Support\TeamWebhooks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

class AlertTeam implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $title, public string $body, public string $url, public string $tag) {}

    public function handle(TeamWebhooks $webhooks): void
    {
        $users = User::whereIn('role', array_filter(Role::cases(), fn (Role $r) => $r->canApprove()))
            ->whereNotNull('email_verified_at')
            ->get();

        Notification::sendNow($users, new TeamAlertNotification($this->title, $this->body, $this->url, $this->tag));
        $webhooks->send($this->title, $this->body, $this->url);
    }
}
