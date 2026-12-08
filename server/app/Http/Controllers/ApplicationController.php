<?php

namespace App\Http\Controllers;

use App\Enums\PolicyEffect;
use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use App\Models\AuditLog;
use App\Models\Policy;
use App\Models\Software;
use App\Support\Catalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ApplicationController extends Controller
{
    public function index(): Response
    {
        $allowed = Policy::active()
            ->where('scope', PolicyScope::Global)
            ->where('matcher', PolicyMatcher::Publisher)
            ->where('effect', PolicyEffect::Allow)
            ->pluck('value')
            ->map(fn (string $v) => strtolower($v))
            ->flip();

        $installed = Software::query()
            ->select('name', DB::raw('COUNT(DISTINCT computer_id) as computers'))
            ->groupBy('name')
            ->pluck('computers', 'name')
            ->mapWithKeys(fn ($count, $name) => [strtolower((string) $name) => (int) $count]);

        return Inertia::render('applications/index', [
            'apps' => collect(Catalog::all())->map(fn (array $app) => [
                ...$app,
                'allowed' => collect($app['publishers'])->contains(fn (string $p) => $allowed->has(strtolower($p))),
                'computers' => $installed->get(strtolower($app['name']), 0),
            ])->values(),
        ]);
    }

    public function update(Request $request, string $slug): RedirectResponse
    {
        $this->authorize('manage');

        $app = Catalog::find($slug) ?? abort(404);
        $allow = $request->validate(['allowed' => ['required', 'boolean']])['allowed'];

        foreach ($app['publishers'] as $publisher) {
            $attributes = ['scope' => PolicyScope::Global, 'matcher' => PolicyMatcher::Publisher, 'value' => $publisher, 'effect' => PolicyEffect::Allow];
            if ($allow) {
                Policy::firstOrCreate($attributes, [
                    'name' => $app['name'],
                    'priority' => 100,
                    'notes' => 'Allowed from the application catalog',
                    'created_by' => $request->user()->id,
                ]);
            } else {
                Policy::where($attributes)->delete();
            }
        }

        AuditLog::record($allow ? 'application.allowed' : 'application.removed', null, ['application' => $slug]);
        Inertia::flash('toast', ['type' => 'success', 'message' => ($allow ? 'Allowed ' : 'Removed ').$app['name']]);

        return back();
    }
}
