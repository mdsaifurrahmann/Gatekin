<?php

namespace App\Http\Controllers;

use App\Enums\PolicyEffect;
use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use App\Enums\WdacMode;
use App\Models\AuditLog;
use App\Models\Computer;
use App\Models\Group;
use App\Models\Policy;
use App\Support\Presets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PolicyController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('policies/index', [
            'policies' => Policy::with(['group:id,name', 'computer:id,hostname', 'creator:id,name'])
                ->get()
                ->sortBy(fn (Policy $p) => [$p->scope->rank(), $p->priority, $p->id])
                ->values()
                ->map(fn (Policy $p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'scope' => $p->scope->value,
                    'target' => $p->group->name ?? $p->computer?->hostname,
                    'matcher' => $p->matcher->value,
                    'value' => $p->value,
                    'signer' => $p->signer,
                    'effect' => $p->effect->value,
                    'priority' => $p->priority,
                    'expires_at' => $p->expires_at?->toIso8601String(),
                    'expired' => $p->expires_at?->isPast() ?? false,
                    'notes' => $p->notes,
                    'created_by' => $p->creator?->name,
                ]),
            'presets' => collect(Presets::all())->map(fn (array $p, string $key) => [
                'key' => $key,
                'name' => $p['name'],
                'description' => $p['description'],
                'rules' => count($p['rules']),
                'enabled' => Policy::where('preset', $key)->exists(),
            ])->values(),
            'groups' => Group::orderBy('name')->get(['id', 'name', 'wdac_mode'])->map(fn (Group $g) => [
                'id' => $g->id, 'name' => $g->name, 'wdac_mode' => $g->wdac_mode->value,
            ]),
            'wdacModes' => collect(WdacMode::cases())->map(fn (WdacMode $m) => ['value' => $m->value, 'label' => $m->label()]),
            'computers' => Computer::orderBy('hostname')->get(['id', 'hostname']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'scope' => ['required', Rule::enum(PolicyScope::class)],
            'group_id' => ['nullable', 'required_if:scope,group', 'exists:groups,id'],
            'computer_id' => ['nullable', 'required_if:scope,computer', 'exists:computers,id'],
            // Elevation is tied to exact files or signed publishers, never a path someone could reuse.
            'matcher' => ['required', Rule::enum(PolicyMatcher::class), Rule::when($request->input('effect') === 'elevate', [Rule::in(['sha256', 'publisher'])])],
            'value' => ['required', 'string', 'max:1024', Rule::when($request->input('matcher') === 'sha256', ['regex:/^[a-fA-F0-9]{64}$/'])],
            'signer' => ['nullable', 'string', 'max:255'],
            'effect' => ['required', Rule::enum(PolicyEffect::class)],
            'priority' => ['nullable', 'integer', 'between:1,1000'],
            'expires_at' => ['nullable', 'required_if:effect,elevate', 'date', 'after:now', Rule::when($request->input('effect') === 'elevate', ['before_or_equal:'.now()->addDays(30)->toDateTimeString()])],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $policy = Policy::create([
            ...$data,
            'value' => match ($data['matcher']) {
                'sha256' => strtolower($data['value']),
                'publisher' => Policy::normalizePublisher($data['value']),
                default => $data['value'],
            },
            'signer' => isset($data['signer']) ? Policy::normalizePublisher($data['signer']) : null,
            'group_id' => $data['scope'] === 'group' ? $data['group_id'] : null,
            'computer_id' => $data['scope'] === 'computer' ? $data['computer_id'] : null,
            'priority' => $data['priority'] ?? 100,
            'created_by' => $request->user()->id,
        ]);
        AuditLog::record('policy.created', $policy, ['effect' => $policy->effect->value, 'matcher' => $policy->matcher->value, 'value' => $policy->value]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Rule {$policy->name} created"]);

        return back();
    }

    public function wdac(Request $request, Group $group): RedirectResponse
    {
        $this->authorize('manage');

        $mode = WdacMode::from($request->validate(['wdac_mode' => ['required', Rule::enum(WdacMode::class)]])['wdac_mode']);
        $group->update(['wdac_mode' => $mode]);
        AuditLog::record('wdac.mode_changed', $group, ['mode' => $mode->value]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Windows App Control in {$group->name}: {$mode->label()}"]);

        return back();
    }

    public function destroy(Policy $policy): RedirectResponse
    {
        $this->authorize('manage');

        $policy->delete();
        AuditLog::record('policy.deleted', $policy, ['name' => $policy->name, 'value' => $policy->value]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Rule {$policy->name} deleted"]);

        return back();
    }
}
