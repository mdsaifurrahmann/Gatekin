<?php

namespace App\Http\Controllers;

use App\Enums\PolicyEffect;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Group;
use App\Models\WebCategory;
use App\Models\WebRule;
use App\Support\WebControl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WebController extends Controller
{
    public function index(): Response
    {
        $enabled = WebCategory::query()->get(['group_id', 'category'])
            ->map(fn (WebCategory $c) => ($c->group_id ?? 'all').':'.$c->category)
            ->values();

        return Inertia::render('web/index', [
            'categories' => collect(WebControl::categories())->map(fn (array $c, string $slug) => [
                'slug' => $slug,
                'name' => $c['name'],
                'description' => $c['description'],
                'count' => count($c['domains']),
            ])->values(),
            'groups' => Group::orderBy('name')->get(['id', 'name']),
            'enabled' => $enabled,
            'rules' => WebRule::with('group:id,name')->orderBy('domain')->get()->map(fn (WebRule $r) => [
                'id' => $r->id,
                'domain' => $r->domain,
                'effect' => $r->effect->value,
                'group' => $r->group?->name,
            ]),
            'blocks' => Event::with('computer:id,hostname')
                ->where('type', 'web.blocked')
                ->latest('occurred_at')
                ->limit(25)
                ->get()
                ->map(fn (Event $e) => [
                    'id' => $e->id,
                    'domain' => $e->data['domain'] ?? null,
                    'query' => $e->data['query'] ?? null,
                    'username' => $e->username,
                    'occurred_at' => $e->occurred_at->toIso8601String(),
                    'computer' => ['id' => $e->computer->id, 'hostname' => $e->computer->hostname],
                ]),
        ]);
    }

    public function category(Request $request, string $category): RedirectResponse
    {
        $this->authorize('manage');

        $definition = WebControl::categories()[$category] ?? abort(404);
        $data = $request->validate([
            'group_id' => ['nullable', 'integer', 'exists:groups,id'],
            'enabled' => ['required', 'boolean'],
        ]);
        $groupId = $request->filled('group_id') ? $request->integer('group_id') : null;
        $group = $groupId === null ? null : Group::query()->whereKey($groupId)->first();

        if ($data['enabled']) {
            WebCategory::firstOrCreate(['group_id' => $groupId, 'category' => $category], ['created_by' => $request->user()->id]);
        } else {
            WebCategory::where('category', $category)->where('group_id', $groupId)->delete();
        }

        AuditLog::record($data['enabled'] ? 'web.category_blocked' : 'web.category_unblocked', $group, ['category' => $category]);
        $where = $group === null ? 'on every computer' : "in {$group->name}";
        Inertia::flash('toast', ['type' => 'success', 'message' => ($data['enabled'] ? 'Blocking ' : 'Stopped blocking ').strtolower($definition['name'])." {$where}"]);

        return back();
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('manage');

        $data = $request->validate([
            'domain' => ['required', 'string', 'max:300'],
            'effect' => ['required', Rule::enum(PolicyEffect::class)->only([PolicyEffect::Allow, PolicyEffect::Deny])],
            'group_id' => ['nullable', 'integer', 'exists:groups,id'],
        ]);
        $domain = WebControl::normalize($data['domain'])
            ?? throw ValidationException::withMessages(['domain' => 'Enter a domain such as example.com.']);
        $groupId = $request->filled('group_id') ? $request->integer('group_id') : null;

        $rule = WebRule::updateOrCreate(
            ['group_id' => $groupId, 'domain' => $domain],
            ['effect' => $data['effect'], 'created_by' => $request->user()->id],
        );
        AuditLog::record('web.rule_saved', $rule->group, ['domain' => $domain, 'effect' => $rule->effect->value]);
        Inertia::flash('toast', ['type' => 'success', 'message' => ($rule->effect === PolicyEffect::Deny ? 'Blocking ' : 'Allowing ').$domain]);

        return back();
    }

    public function destroy(WebRule $rule): RedirectResponse
    {
        $this->authorize('manage');

        $rule->delete();
        AuditLog::record('web.rule_deleted', $rule->group, ['domain' => $rule->domain]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Removed the rule for {$rule->domain}"]);

        return back();
    }
}
