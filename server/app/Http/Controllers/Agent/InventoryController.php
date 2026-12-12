<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\Computer;
use App\Models\Event;
use App\Models\Software;
use App\Support\Hardening;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var Computer $computer */
        $computer = $request->attributes->get('computer');

        $request->validate([
            'software' => ['present', 'array', 'max:5000'],
            'software.*.name' => ['required', 'string', 'max:255'],
            'software.*.version' => ['nullable', 'string', 'max:64'],
            'software.*.publisher' => ['nullable', 'string', 'max:255'],
            'software.*.bundle_id' => ['nullable', 'string', 'max:255'],
            'software.*.path' => ['nullable', 'string', 'max:1024'],
            'hardening' => ['sometimes', 'array:'.implode(',', Hardening::CHECKS)],
            'hardening.*' => ['boolean'],
        ]);

        $now = now();
        $incoming = $request->collect('software')
            ->map(fn (array $s) => [
                'key' => Str::lower($s['bundle_id'] ?? $s['name']),
                'name' => $s['name'],
                'version' => $s['version'] ?? null,
                'publisher' => $s['publisher'] ?? null,
                'bundle_id' => $s['bundle_id'] ?? null,
                'path' => $s['path'] ?? null,
            ])
            ->keyBy('key');

        DB::transaction(function () use ($request, $computer, $incoming, $now) {
            $existing = Software::where('computer_id', $computer->id)->get()->keyBy('key');
            $firstReport = $computer->inventory_at === null;
            $events = [];

            foreach ($incoming as $key => $item) {
                $current = $existing->get($key);
                if ($current === null) {
                    Software::create([...$item, 'computer_id' => $computer->id, 'first_seen_at' => $now, 'last_seen_at' => $now]);
                    $events[] = $this->event($computer, 'install.detected', $item, $now);
                } else {
                    if ($current->version !== $item['version']) {
                        $events[] = $this->event($computer, 'install.updated', [...$item, 'previous' => $current->version], $now);
                    }
                    $current->update([...$item, 'last_seen_at' => $now]);
                }
            }

            foreach ($existing->diffKeys($incoming) as $gone) {
                $events[] = $this->event($computer, 'install.removed', $gone->only(['name', 'version', 'publisher', 'path']), $now);
                $gone->delete();
            }

            // The agent's install watcher reports changes as they happen, with
            // the approval status; only fill in what it did not already report.
            $events = array_values(array_filter($events, fn (array $e) => ! Event::query()
                ->where('computer_id', $computer->id)
                ->where('type', $e['type'])
                ->where('data->name', json_decode((string) $e['data'], true)['name'] ?? '')
                ->where('occurred_at', '>=', $now->copy()->subDays(7))
                ->exists()));

            if (! $firstReport && $events !== []) {
                Event::insert($events);
            }

            $computer->forceFill([
                'inventory_at' => $now,
                'hardening' => $request->has('hardening') ? $request->collect('hardening')->map(fn ($v) => (bool) $v)->all() : $computer->hardening,
            ])->save();
        });

        return response()->json(['software' => $incoming->count()]);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function event(Computer $computer, string $type, array $item, \DateTimeInterface $now): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'computer_id' => $computer->id,
            'type' => $type,
            'action' => 'detected',
            'severity' => 'info',
            'occurred_at' => $now,
            'path' => $item['path'] ?? null,
            'publisher' => $item['publisher'] ?? null,
            'data' => json_encode(array_filter(['name' => $item['name'], 'version' => $item['version'] ?? null, 'previous' => $item['previous'] ?? null])),
            'created_at' => $now,
        ];
    }
}
