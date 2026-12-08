<?php

namespace App\Notifications\Channels;

use App\Models\PushSubscription;
use App\Models\User;
use App\Support\PushSender;
use Illuminate\Notifications\Notification;

class WebPushChannel
{
    public function __construct(private PushSender $sender) {}

    public function send(User $user, Notification $notification): void
    {
        if (! method_exists($notification, 'toWebPush')) {
            return;
        }

        /** @var array<string, mixed> $payload */
        $payload = $notification->toWebPush($user);

        $user->pushSubscriptions()->each(function (PushSubscription $subscription) use ($payload) {
            if (! $this->sender->send($subscription, $payload)) {
                $subscription->delete();
            }
        });
    }
}
