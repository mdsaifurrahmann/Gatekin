<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Channels\WebPushChannel;
use Illuminate\Notifications\Notification;

class TestPushNotification extends Notification
{
    /** @return list<string> */
    public function via(User $user): array
    {
        return [WebPushChannel::class];
    }

    /** @return array<string, string> */
    public function toWebPush(User $user): array
    {
        return [
            'title' => 'Gatekin notifications work',
            'body' => 'You will get a notification like this when someone asks for software.',
            'url' => route('dashboard'),
            'tag' => 'test',
        ];
    }
}
