<?php

namespace App\Notifications;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Notifications\Channels\WebPushChannel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ApprovalRequestedNotification extends Notification
{
    public function __construct(public ApprovalRequest $request) {}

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
        $request = $this->request;

        return (new MailMessage)
            ->subject("Approval needed: {$request->file_name} on {$request->computer->hostname}")
            ->greeting('Someone is waiting for you')
            ->line(($request->username ?? 'A user')." asked to run {$request->file_name} on {$request->computer->hostname}.")
            ->when($request->reason, fn (MailMessage $mail) => $mail->line("Reason: \"{$request->reason}\""))
            ->line('Publisher: '.($request->publisher ?? 'not signed'))
            ->action('Review request', $this->url())
            ->line('Approving creates an allow rule with the scope and duration you choose.');
    }

    /** @return array<string, string> */
    public function toWebPush(User $user): array
    {
        $request = $this->request;

        return [
            'title' => "Approval needed: {$request->file_name}",
            'body' => ($request->username ?? 'A user')." on {$request->computer->hostname}".($request->reason ? ": {$request->reason}" : ''),
            'url' => $this->url(),
            'tag' => "request-{$request->id}",
        ];
    }

    private function url(): string
    {
        return route('requests.index', ['selected' => $this->request->id]);
    }
}
