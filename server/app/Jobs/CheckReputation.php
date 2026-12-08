<?php

namespace App\Jobs;

use App\Models\HashReputation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

class CheckReputation implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $sha256) {}

    public static function enabled(): bool
    {
        return filled(config('gatekin.virustotal_key'));
    }

    public function handle(): void
    {
        $existing = HashReputation::find($this->sha256);
        if (! self::enabled() || ($existing?->isFresh() ?? false)) {
            return;
        }

        $response = Http::timeout(10)
            ->withHeaders(['x-apikey' => (string) config('gatekin.virustotal_key')])
            ->get("https://www.virustotal.com/api/v3/files/{$this->sha256}");

        if (! $response->successful() && $response->status() !== 404) {
            return;
        }

        $stats = (array) $response->json('data.attributes.last_analysis_stats', []);

        HashReputation::updateOrCreate(['sha256' => $this->sha256], [
            'found' => $response->successful(),
            'malicious' => (int) ($stats['malicious'] ?? 0),
            'suspicious' => (int) ($stats['suspicious'] ?? 0),
            'harmless' => (int) ($stats['harmless'] ?? 0),
            'undetected' => (int) ($stats['undetected'] ?? 0),
            'label' => $response->json('data.attributes.popular_threat_classification.suggested_threat_label'),
            'checked_at' => now(),
        ]);
    }
}
