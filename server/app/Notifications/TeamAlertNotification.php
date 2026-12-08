<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Channels\WebPushChannel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TeamAlertNotification extends Notification
{
    public function __construct(public string $title, public string $body, public string $url, public string $tag) {}

    /** @return list<string> */
    public function via(User $user): array
    {
        return array_values(array_filter([
            $user->notify_email ? 'mail' : null,
            $user->pushSubscriptions()->exists() ? WebPushChannel::class : null,
        ]));
    }

    public function toMail(User $user): MailMessage
    {
        return (new MailMessage)
            ->error()
            ->subject($this->title)
            ->line($this->body)
            ->action('Open in Gatekin', $this->url);
    }

    /** @return array<string, string> */
    public function toWebPush(User $user): array
    {
        return ['title' => $this->title, 'body' => $this->body, 'url' => $this->url, 'tag' => $this->tag];
    }
}
