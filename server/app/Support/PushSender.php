<?php

namespace App\Support;

use App\Models\PushSubscription;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class PushSender
{
    private ?WebPush $client = null;

    public function isConfigured(): bool
    {
        return filled(config('gatekin.vapid.public_key')) && filled(config('gatekin.vapid.private_key'));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return bool false when the browser revoked the subscription
     */
    public function send(PushSubscription $subscription, array $payload): bool
    {
        if (! $this->isConfigured()) {
            return true;
        }

        $report = $this->client()->sendOneNotification(
            Subscription::create([
                'endpoint' => $subscription->endpoint,
                'publicKey' => $subscription->public_key,
                'authToken' => $subscription->auth_token,
                'contentEncoding' => $subscription->content_encoding,
            ]),
            (string) json_encode($payload),
            ['TTL' => 3600, 'urgency' => 'high', 'topic' => substr(md5((string) ($payload['tag'] ?? '')), 0, 32)],
        );

        if (! $report->isSuccess() && ! $report->isSubscriptionExpired()) {
            logger()->warning('Push notification failed', ['reason' => $report->getReason()]);
        }

        return ! $report->isSubscriptionExpired();
    }

    private function client(): WebPush
    {
        return $this->client ??= new WebPush(['VAPID' => [
            'subject' => (string) config('gatekin.vapid.subject'),
            'publicKey' => (string) config('gatekin.vapid.public_key'),
            'privateKey' => (string) config('gatekin.vapid.private_key'),
        ]]);
    }
}
