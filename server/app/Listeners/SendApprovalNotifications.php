<?php

namespace App\Listeners;

use App\Events\ApprovalRequested;
use App\Jobs\CheckReputation;
use App\Jobs\NotifyApprovers;

class SendApprovalNotifications
{
    public function handle(ApprovalRequested $event): void
    {
        NotifyApprovers::dispatchAfterResponse($event->request);

        if (CheckReputation::enabled()) {
            CheckReputation::dispatch($event->request->sha256);
        }
    }
}
