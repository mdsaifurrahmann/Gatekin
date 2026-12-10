<?php

namespace App\Http\Controllers;

use App\Models\AgentRelease;
use App\Models\AuditLog;
use App\Models\Computer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ReleaseController extends Controller
{
    public function index(): Response
    {
        $versions = Computer::query()
            ->whereNotNull('agent_version')
            ->selectRaw('agent_version, COUNT(*) as computers')
            ->groupBy('agent_version')
            ->pluck('computers', 'agent_version');

        return Inertia::render('releases/index', [
            'keyConfigured' => filled(config('gatekin.release_public_key')),
            'releases' => AgentRelease::query()->latest('id')->get()->map(fn (AgentRelease $r) => [
                'id' => $r->id,
                'version' => $r->version,
                'platform' => $r->platform,
                'sha256' => $r->sha256,
                'size' => $r->size,
                'active' => $r->active,
                'created_at' => $r->created_at?->toIso8601String(),
                'computers' => (int) ($versions[$r->version] ?? 0),
            ]),
        ]);
    }

    public function update(Request $request, AgentRelease $release): RedirectResponse
    {
        $this->authorize('manage');

        $active = $request->boolean('active');
        $request->validate(['active' => ['required', 'boolean']]);
        $release->update(['active' => $active]);
        AuditLog::record($active ? 'release.activated' : 'release.paused', $release, ['version' => $release->version, 'platform' => $release->platform]);
        Inertia::flash('toast', ['type' => 'success', 'message' => ($active ? 'Rolling out ' : 'Paused ')."{$release->version} for {$release->platform}"]);

        return back();
    }
}
