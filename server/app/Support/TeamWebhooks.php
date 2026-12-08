<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Throwable;

class TeamWebhooks
{
    public function isConfigured(): bool
    {
        $c = config('gatekin.webhooks');

        return filled($c['slack_url']) || filled($c['url']) || (filled($c['telegram_bot_token']) && filled($c['telegram_chat_id']));
    }

    public function send(string $title, string $body, string $url): void
    {
        $c = config('gatekin.webhooks');
        $text = "*{$title}*\n{$body}\n{$url}";

        if (filled($c['slack_url'])) {
            $this->post($c['slack_url'], ['text' => $text]);
        }

        if (filled($c['telegram_bot_token']) && filled($c['telegram_chat_id'])) {
            $this->post("https://api.telegram.org/bot{$c['telegram_bot_token']}/sendMessage", [
                'chat_id' => $c['telegram_chat_id'],
                'text' => "{$title}\n{$body}\n{$url}",
                'disable_web_page_preview' => true,
            ]);
        }

        if (filled($c['url'])) {
            $this->post($c['url'], ['title' => $title, 'body' => $body, 'url' => $url, 'source' => 'gatekin']);
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function post(string $url, array $payload): void
    {
        try {
            Http::timeout(5)->retry(2, 200, throw: false)->asJson()->post($url, $payload);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
