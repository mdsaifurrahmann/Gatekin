<?php

namespace App\Http\Controllers;

use App\Enums\PolicyEffect;
use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use App\Enums\ProtectionMode;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Group;
use App\Models\Policy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class BaselineController extends Controller
{
    public function show(Group $group): Response
    {
        return Inertia::render('groups/baseline', [
            'group' => [
                'id' => $group->id,
                'name' => $group->name,
                'mode' => $group->mode->value,
                'learning_until' => $group->learning_until?->toIso8601String(),
                'computers_count' => $group->computers()->count(),
            ],
            'items' => $this->items($group),
        ]);
    }

    public function store(Request $request, Group $group): RedirectResponse
    {
        $this->authorize('manage');

        $data = $request->validate([
            'items' => ['array', 'max:2000'],
            'items.*.matcher' => ['required', 'in:publisher,sha256'],
            'items.*.value' => ['required', 'string', 'max:255'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'secure' => ['boolean'],
        ]);

        foreach ($data['items'] ?? [] as $item) {
            Policy::firstOrCreate([
                'scope' => PolicyScope::Group,
                'group_id' => $group->id,
                'matcher' => PolicyMatcher::from($item['matcher']),
                'value' => $item['matcher'] === 'sha256' ? strtolower($item['value']) : Policy::normalizePublisher($item['value']),
                'effect' => PolicyEffect::Allow,
            ], [
                'name' => $item['name'],
                'priority' => 100,
                'notes' => 'Approved from the learning baseline',
                'created_by' => $request->user()->id,
            ]);
        }

        $count = count($data['items'] ?? []);
        AuditLog::record('group.baseline_approved', $group, ['rules' => $count, 'secure' => (bool) ($data['secure'] ?? false)]);

        if ($data['secure'] ?? false) {
            $group->update(['mode' => ProtectionMode::Secure, 'learning_until' => null]);
        }

        $apps = $count.' '.Str::plural('app', $count);
        Inertia::flash('toast', ['type' => 'success', 'message' => ($data['secure'] ?? false)
            ? "Allowed {$apps} and switched {$group->name} to secure"
            : "Allowed {$apps} for {$group->name}"]);

        return to_route('groups.baseline', $group);
    }

    /** @return list<array<string, mixed>> */
    private function items(Group $group): array
    {
        $allowed = Policy::active()
            ->where('effect', PolicyEffect::Allow)
            ->where(fn ($q) => $q->where('scope', PolicyScope::Global)->orWhere('group_id', $group->id))
            ->get(['matcher', 'value'])
            ->map(fn (Policy $p) => $p->matcher->value.':'.strtolower($p->value))
            ->flip()
            ->all();

        return array_values(Event::query()
            ->where('action', 'learned')
            ->whereIn('computer_id', $group->computers()->select('id'))
            ->whereNotNull('sha256')
            ->get(['computer_id', 'path', 'sha256', 'publisher', 'occurred_at'])
            ->groupBy(fn (Event $e) => filled($e->publisher) ? 'publisher:'.strtolower(Policy::normalizePublisher((string) $e->publisher)) : 'sha256:'.$e->sha256)
            ->reject(fn (Collection $events, string $key) => isset($allowed[$key]))
            ->map(function (Collection $events, string $key) {
                [$matcher] = explode(':', $key, 2);
                /** @var Event $first */
                $first = $events->first();
                $names = $events->map(fn (Event $e) => basename(str_replace('\\', '/', (string) $e->path)))->unique()->values();

                return [
                    'key' => $key,
                    'matcher' => $matcher,
                    'value' => $matcher === 'publisher' ? Policy::normalizePublisher((string) $first->publisher) : $first->sha256,
                    'name' => $matcher === 'publisher' ? $names->first().' ('.Policy::normalizePublisher((string) $first->publisher).')' : $names->first(),
                    'apps' => $names->take(5)->all(),
                    'more_apps' => max(0, $names->count() - 5),
                    'path' => $first->path,
                    'computers' => $events->pluck('computer_id')->unique()->count(),
                    'launches' => $events->count(),
                    'last_seen_at' => $events->max('occurred_at')?->toIso8601String(),
                ];
            })
            ->sortByDesc('computers')
            ->all());
    }
}
