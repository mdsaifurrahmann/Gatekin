<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Group;
use App\Models\NetworkBlock;
use App\Models\RingfenceRule;
use App\Support\RingfencePresets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RingfenceController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('ringfence/index', [
            'rules' => RingfenceRule::with('group:id,name')->orderBy('name')->get()->map(fn (RingfenceRule $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'group' => $r->group?->name,
                'parents' => $r->parents,
                'children' => $r->children,
                'enabled' => $r->enabled,
            ]),
            'presets' => collect(RingfencePresets::all())->map(fn (array $p, string $slug) => [
                'slug' => $slug, 'name' => $p['name'], 'description' => $p['description'],
            ])->values(),
            'networkBlocks' => NetworkBlock::with('group:id,name')->orderBy('name')->get()->map(fn (NetworkBlock $b) => [
                'id' => $b->id,
                'name' => $b->name,
                'program' => $b->program,
                'group' => $b->group?->name,
            ]),
            'groups' => Group::orderBy('name')->get(['id', 'name']),
            'events' => Event::with('computer:id,hostname')
                ->where('type', 'ringfence')
                ->latest('occurred_at')
                ->limit(50)
                ->get()
                ->map(fn (Event $e) => [
                    'id' => $e->id,
                    'action' => $e->action,
                    'occurred_at' => $e->occurred_at->toIso8601String(),
                    'username' => $e->username,
                    'computer' => ['id' => $e->computer->id, 'hostname' => $e->computer->hostname],
                    'child' => $e->path,
                    'parent' => is_string($e->data['parent'] ?? null) ? $e->data['parent'] : null,
                    'rule' => is_string($e->data['rule'] ?? null) ? $e->data['rule'] : null,
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('manage');

        if ($request->filled('preset')) {
            $preset = RingfencePresets::all()[(string) $request->input('preset')] ?? abort(422);
            $data = ['name' => $preset['name'], 'parents' => $preset['parents'], 'children' => $preset['children'], 'group_id' => null];
        } else {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'parents' => ['required', 'string', 'max:4000'],
                'children' => ['required', 'string', 'max:4000'],
                'group_id' => ['nullable', 'integer', Rule::exists('groups', 'id')],
            ]);
            $data['parents'] = self::patterns($data['parents']);
            $data['children'] = self::patterns($data['children']);
        }

        $rule = RingfenceRule::create([...$data, 'created_by' => $request->user()?->id]);
        AuditLog::record('ringfence.created', $rule, ['name' => $rule->name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Ringfence added: {$rule->name}"]);

        return back();
    }

    public function update(Request $request, RingfenceRule $rule): RedirectResponse
    {
        $this->authorize('manage');

        $rule->update(['enabled' => $request->validate(['enabled' => ['required', 'boolean']])['enabled']]);
        AuditLog::record($rule->enabled ? 'ringfence.enabled' : 'ringfence.disabled', $rule, ['name' => $rule->name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => ($rule->enabled ? 'Turned on: ' : 'Turned off: ').$rule->name]);

        return back();
    }

    public function destroy(RingfenceRule $rule): RedirectResponse
    {
        $this->authorize('manage');

        $rule->delete();
        AuditLog::record('ringfence.deleted', null, ['name' => $rule->name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Ringfence removed: {$rule->name}"]);

        return back();
    }

    public function blockNetwork(Request $request): RedirectResponse
    {
        $this->authorize('manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            // An absolute Windows path, optionally starting with an environment variable; no quotes.
            'program' => ['required', 'string', 'max:1024', 'regex:/^([a-zA-Z]:\\\\|%[A-Za-z_]+%\\\\)[^"\'\n]+$/'],
            'group_id' => ['nullable', 'integer', Rule::exists('groups', 'id')],
        ], ['program.regex' => 'Use the full Windows path, such as C:\\Program Files\\App\\app.exe.']);

        $block = NetworkBlock::create([...$data, 'created_by' => $request->user()?->id]);
        AuditLog::record('network.blocked', $block, ['name' => $block->name, 'program' => $block->program]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$block->name} is cut off from the network"]);

        return back();
    }

    public function unblockNetwork(NetworkBlock $block): RedirectResponse
    {
        $this->authorize('manage');

        $block->delete();
        AuditLog::record('network.unblocked', null, ['name' => $block->name, 'program' => $block->program]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$block->name} can use the network again"]);

        return back();
    }

    /** @return list<string> One pattern per line or comma, trimmed and de-duplicated. */
    private static function patterns(string $input): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\n,]+/', $input) ?: []), fn (string $p) => $p !== '')));
    }
}
