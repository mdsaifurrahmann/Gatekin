<?php

namespace App\Jobs;

use App\Enums\Role;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Notifications\ApprovalRequestedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

class NotifyApprovers implements ShouldQueue
{
    use Queueable;

    public function __construct(public ApprovalRequest $request) {}

    public function handle(): void
    {
        $approvers = User::whereIn('role', array_filter(Role::cases(), fn (Role $r) => $r->canApprove()))
            ->whereNotNull('email_verified_at')
            ->get();

        Notification::sendNow($approvers, new ApprovalRequestedNotification($this->request->load('computer')));
    }
}
