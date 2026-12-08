<?php

namespace App\Listeners;

use App\Events\ApprovalRequested;
use App\Jobs\NotifyApprovers;

class SendApprovalNotifications
{
    public function handle(ApprovalRequested $event): void
    {
        NotifyApprovers::dispatchAfterResponse($event->request);
    }
}
