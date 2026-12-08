<?php

namespace App\Http\Controllers\Agent;

use App\Enums\PolicyEffect;
use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use App\Enums\ProtectionMode;
use App\Http\Controllers\Controller;
use App\Models\Computer;
use App\Models\Event;
use App\Models\Policy;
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

        if ($computer->effectiveMode() === ProtectionMode::Installation) {
            $this->allowInstalled($computer, $rows);
        }

        return response()->json(['accepted' => array_column($rows, 'uuid')]);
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
                'notes' => 'Installed while the computer was in installation mode',
            ]));
    }
}
