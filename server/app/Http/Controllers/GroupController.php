<?php

namespace App\Http\Controllers;

use App\Enums\ProtectionMode;
use App\Models\AuditLog;
use App\Models\EnrollmentToken;
use App\Models\Group;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class GroupController extends Controller
{
    public function index(Request $request): Response
    {
        $canManage = $request->user()->can('manage');

        return Inertia::render('groups/index', [
            'groups' => Group::withCount('computers')
                ->with(['enrollmentTokens' => fn ($q) => $q->whereNull('revoked_at')->latest()])
                ->orderBy('name')
                ->get()
                ->map(fn (Group $g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                    'description' => $g->description,
                    'mode' => $g->mode->value,
                    'learning_until' => $g->learning_until?->toIso8601String(),
                    'auto_approve_catalog' => $g->auto_approve_catalog,
                    'computers_count' => $g->computers_count,
                    'tokens' => $g->enrollmentTokens->map(fn (EnrollmentToken $t) => [
                        'id' => $t->id,
                        'name' => $t->name,
                        'prefix' => $t->token_prefix,
                        'token' => $canManage ? $t->token : null,
                        'uses' => $t->uses,
                        'max_uses' => $t->max_uses,
                        'expires_at' => $t->expires_at?->toIso8601String(),
                        'usable' => $t->isUsable(),
                    ]),
                ]),
            'serverUrl' => rtrim((string) config('app.url'), '/'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'unique:groups,name'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $group = Group::create([
            ...$data,
            'mode' => ProtectionMode::Learning,
            'learning_until' => now()->addDays((int) config('gatekin.learning_days')),
        ]);
        EnrollmentToken::issue($group);
        AuditLog::record('group.created', $group);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Group {$group->name} created"]);

        return back();
    }

    public function update(Request $request, Group $group): RedirectResponse
    {
        $this->authorize('manage');

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('groups', 'name')->ignore($group)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mode' => ['sometimes', Rule::enum(ProtectionMode::class)->except([ProtectionMode::Installation])],
            'auto_approve_catalog' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['mode'])) {
            $data['learning_until'] = $data['mode'] === ProtectionMode::Learning->value
                ? now()->addDays((int) config('gatekin.learning_days'))
                : null;
        }

        $group->update($data);
        AuditLog::record('group.updated', $group, array_map(fn ($v) => (string) $v, $data));

        Inertia::flash('toast', ['type' => 'success', 'message' => "Group {$group->name} updated"]);

        return back();
    }

    public function destroy(Group $group): RedirectResponse
    {
        $this->authorize('manage');

        if ($group->computers()->exists()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Move or remove its computers first']);

            return back();
        }

        $group->delete();
        AuditLog::record('group.deleted', $group);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Group {$group->name} deleted"]);

        return back();
    }
}
