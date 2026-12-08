<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WeeklyDigestNotification extends Notification
{
    /**
     * @param  array{blocked: int, approved: int, rejected: int, pending: int, tamper: list<string>, offline: list<string>, top: list<array{name: string, total: int}>}  $stats
     */
    public function __construct(public array $stats) {}

    /** @return list<string> */
    public function via(User $user): array
    {
        return ['mail'];
    }

    public function toMail(User $user): MailMessage
    {
        $s = $this->stats;
        $mail = (new MailMessage)
            ->subject("Gatekin weekly: {$s['blocked']} blocked, {$s['pending']} waiting")
            ->greeting('Your week in Gatekin')
            ->line("Blocked launches: {$s['blocked']}")
            ->line("Requests approved: {$s['approved']}, rejected: {$s['rejected']}, still waiting: {$s['pending']}");

        if ($s['tamper'] !== []) {
            $mail->line('Tamper alerts on: '.implode(', ', $s['tamper']));
        }

        if ($s['offline'] !== []) {
            $mail->line('Offline for over a day: '.implode(', ', $s['offline']));
        }

        foreach ($s['top'] as $i => $row) {
            $mail->line(($i === 0 ? 'Most blocked: ' : '').$row['name'].' ('.$row['total'].')');
        }

        return $s['pending'] > 0
            ? $mail->action('Review waiting requests', route('requests.index'))
            : $mail->action('Open Gatekin', route('dashboard'));
    }
}
