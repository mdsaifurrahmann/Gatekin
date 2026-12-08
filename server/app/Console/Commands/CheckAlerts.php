<?php

namespace App\Console\Commands;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Computer;
use App\Models\Event;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gatekin:check-alerts')]
#[Description('Raise alerts for offline computers and spikes in blocked launches')]
class CheckAlerts extends Command
{
    public function handle(): int
    {
        $hours = (int) config('gatekin.alerts.offline_after_hours');
        $cutoff = now()->subHours($hours);

        foreach (Computer::whereNotNull('last_seen_at')->get() as $computer) {
            $key = AlertType::Offline->value."-{$computer->id}";
            if ($computer->last_seen_at < $cutoff) {
                Alert::raise(AlertType::Offline, $key, $computer, "{$computer->hostname} is offline", "It has not checked in for more than {$hours} hours. The agent may have been removed or the computer is switched off.");
            } else {
                Alert::resolveKey($key);
            }
        }

        $threshold = (int) config('gatekin.alerts.spike_per_hour');
        Event::query()
            ->where('action', 'blocked')
            ->where('occurred_at', '>=', now()->subHour())
            ->selectRaw('computer_id, COUNT(*) as total')
            ->groupBy('computer_id')
            ->havingRaw('COUNT(*) >= ?', [$threshold])
            ->get()
            ->each(function (Event $row) {
                $computer = Computer::find($row->computer_id);
                if ($computer === null) {
                    return;
                }
                $total = (int) $row->getAttribute('total');
                Alert::raise(AlertType::BlockSpike, AlertType::BlockSpike->value."-{$computer->id}", $computer, "Block spike on {$computer->hostname}", "{$total} launches were blocked in the last hour. Someone may be trying many tools, or an approved app needs a rule.");
            });

        return self::SUCCESS;
    }
}
