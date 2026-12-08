<?php

namespace App\Console\Commands;

use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use App\Models\Event;
use App\Models\User;
use App\Notifications\WeeklyDigestNotification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

#[Signature('gatekin:digest')]
#[Description('Email the weekly summary to everyone who approves requests')]
class SendWeeklyDigest extends Command
{
    public function handle(): int
    {
        $since = now()->subWeek();

        $stats = [
            'blocked' => Event::where('action', 'blocked')->where('occurred_at', '>=', $since)->count(),
            'approved' => ApprovalRequest::where('status', RequestStatus::Approved)->where('decided_at', '>=', $since)->count(),
            'rejected' => ApprovalRequest::where('status', RequestStatus::Rejected)->where('decided_at', '>=', $since)->count(),
            'pending' => ApprovalRequest::where('status', RequestStatus::Pending)->count(),
            'tamper' => array_values(Computer::whereNotNull('tamper_detected_at')->orderBy('hostname')->pluck('hostname')->map(fn ($h) => (string) $h)->all()),
            'offline' => array_values(Computer::where('last_seen_at', '<', now()->subDay())->orderBy('hostname')->pluck('hostname')->map(fn ($h) => (string) $h)->all()),
            'top' => array_values(Event::where('action', 'blocked')->where('occurred_at', '>=', $since)->whereNotNull('path')
                ->selectRaw('path, COUNT(*) as total')->groupBy('path')->orderByDesc('total')->limit(5)->get()
                ->map(fn (Event $e) => ['name' => basename(str_replace('\\', '/', (string) $e->path)), 'total' => (int) $e->getAttribute('total')])
                ->all()),
        ];

        $users = User::whereIn('role', array_filter(Role::cases(), fn (Role $r) => $r->canApprove()))
            ->whereNotNull('email_verified_at')
            ->where('notify_email', true)
            ->get();

        Notification::send($users, new WeeklyDigestNotification($stats));
        $this->info("Digest sent to {$users->count()} people.");

        return self::SUCCESS;
    }
}
