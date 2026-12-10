<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class UserInvitedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $token, public string $invitedBy) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $url = route('password.reset', ['token' => $this->token, 'email' => $notifiable->email]);
        $minutes = (int) config('auth.passwords.users.expire');

        return (new MailMessage)
            ->subject('You have been added to Gatekin')
            ->greeting("Hello {$notifiable->name},")
            ->line("{$this->invitedBy} added you to the Gatekin cockpit as {$notifiable->role->label()}.")
            ->action('Set your password', $url)
            ->line("The link works for {$minutes} minutes. After that, use Forgot password on the sign-in page with this email address.");
    }
}
