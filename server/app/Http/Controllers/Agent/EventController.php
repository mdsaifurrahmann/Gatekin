<?php

namespace App\Http\Controllers\Agent;

use App\Enums\AlertType;
use App\Enums\PolicyEffect;
use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use App\Enums\ProtectionMode;
use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\Computer;
use App\Models\Event;
use App\Models\Policy;
use App\Support\Presets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class EventController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var Computer $computer */
        $computer = $request->attributes->get('computer');

        $data = $request->validate([
            'events' => ['required', 'array', 'max:500'],
            'events.*.uuid' => ['required', 'uuid'],
            'events.*.type' => ['required', 'string', 'max:48'],
            'events.*.action' => ['nullable', 'in:allowed,blocked,learned,detected'],
            'events.*.severity' => ['nullable', 'in:info,warning,critical'],
            'events.*.occurred_at' => ['required', 'date'],
            'events.*.username' => ['nullable', 'string', 'max:255'],
            'events.*.path' => ['nullable', 'string', 'max:1024'],
            'events.*.sha256' => ['nullable', 'string', 'size:64'],
            'events.*.publisher' => ['nullable', 'string', 'max:255'],
            'events.*.data' => ['nullable', 'array'],
        ]);

        $now = now();
        $rows = array_values(array_map(fn (array $e) => [
            'uuid' => $e['uuid'],
            'computer_id' => $computer->id,
            'type' => $e['type'],
            'action' => $e['action'] ?? null,
            'severity' => $e['severity'] ?? 'info',
            'occurred_at' => Carbon::parse($e['occurred_at'])->utc(),
            'username' => $e['username'] ?? null,
            'path' => $e['path'] ?? null,
            'sha256' => isset($e['sha256']) ? strtolower($e['sha256']) : null,
            'publisher' => $e['publisher'] ?? null,
            'data' => isset($e['data']) ? json_encode($e['data']) : null,
            'created_at' => $now,
        ], $data['events']));

        Event::insertOrIgnore($rows);

        $tamper = collect($rows)->firstWhere('type', 'agent.tamper');
        if ($tamper !== null) {
            $detail = json_decode((string) $tamper['data'], true);
            $computer->flagTamper('The agent reported tampering'.(is_array($detail) && isset($detail['reason']) ? ': '.$detail['reason'] : '.'));
        }

        if (collect($rows)->contains('type', 'web.hosts_restored')) {
            $computer->flagTamper('Someone edited the Gatekin section of the hosts file. The agent put the web block list back.');
        }

        if (collect($rows)->contains('type', 'network.rules_restored')) {
            $computer->flagTamper('Someone removed Gatekin firewall rules. The agent put them back.');
        }

        if (collect($rows)->contains('type', 'web.dns_restored')) {
            $computer->flagTamper('Someone changed the DNS servers away from Gatekin. The agent pointed them back.');
        }

        $this->alertPresetMatches($computer, $rows);

        if ($computer->effectiveMode() === ProtectionMode::Installation) {
            $this->allowInstalled($computer, $rows);
        }

        return response()->json(['accepted' => array_column($rows, 'uuid')]);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function alertPresetMatches(Computer $computer, array $rows): void
    {
        $hits = collect($rows)
            ->filter(fn (array $e) => $e['action'] === 'blocked')
            ->mapWithKeys(fn (array $e) => [(int) (json_decode((string) $e['data'], true)['rule_id'] ?? 0) => $e])
            ->forget(0);

        if ($hits->isEmpty()) {
            return;
        }

        Policy::whereIn('id', $hits->keys())->whereNotNull('preset')->get()
            ->unique('preset')
            ->each(function (Policy $policy) use ($computer, $hits) {
                $preset = Presets::all()[$policy->preset]['name'] ?? $policy->preset;
                $file = basename(str_replace('\\', '/', (string) $hits[$policy->id]['path']));
                Alert::raise(
                    AlertType::Preset,
                    "preset-{$computer->id}-{$policy->preset}",
                    $computer,
                    "Blocked on {$computer->hostname}: {$file}",
                    "Matched the preset {$preset}. Someone tried to run it as ".($hits[$policy->id]['username'] ?? 'an unknown user').'.',
                );
            });
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function allowInstalled(Computer $computer, array $rows): void
    {
        collect($rows)
            ->filter(fn (array $e) => $e['action'] === 'learned' && $e['sha256'])
            ->unique('sha256')
            ->each(fn (array $e) => Policy::firstOrCreate([
                'scope' => PolicyScope::Computer,
                'computer_id' => $computer->id,
                'matcher' => PolicyMatcher::Sha256,
                'value' => $e['sha256'],
                'effect' => PolicyEffect::Allow,
            ], [
                'name' => basename(str_replace('\\', '/', (string) $e['path'])),
                'priority' => 100,
                'notes' => Policy::INSTALLATION_NOTE,
            ]));
    }
}
