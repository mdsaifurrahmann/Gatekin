<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Software;
use App\Models\SoftwareMinimum;
use App\Support\SoftwareVersions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SoftwareController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search'));
        $selected = trim((string) $request->query('name'));

        $apps = Software::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('publisher', 'like', "%{$search}%")))
            ->select('name', DB::raw('MAX(publisher) as publisher'), DB::raw('COUNT(DISTINCT computer_id) as computers'), DB::raw('COUNT(DISTINCT version) as versions'), DB::raw('MAX(first_seen_at) as newest'))
            ->groupBy('name')
            ->orderByDesc('computers')
            ->orderBy('name')
            ->limit(500)
            ->get()
            ->map(fn (Software $s) => [
                'name' => $s->name,
                'publisher' => $s->publisher,
                'computers' => (int) $s->getAttribute('computers'),
                'versions' => (int) $s->getAttribute('versions'),
            ]);
        $summary = SoftwareVersions::summarize($apps->map(fn (array $a): string => $a['name'])->values()->all());
        $apps = $apps->map(fn (array $a) => [...$a, ...$summary[$a['name']]]);
        $selectedSummary = $selected === '' ? null : (SoftwareVersions::summarize([$selected])[$selected]);

        return Inertia::render('software/index', [
            'apps' => $apps,
            'filters' => ['search' => $search, 'name' => $selected],
            'selected' => $selectedSummary,
            'installs' => $selected === '' ? [] : Software::with('computer:id,hostname,os')
                ->where('name', $selected)
                ->orderByDesc('version')
                ->get()
                ->map(fn (Software $s) => [
                    'computer' => ['id' => $s->computer->id, 'hostname' => $s->computer->hostname, 'os' => $s->computer->os],
                    'version' => $s->version,
                    'status' => SoftwareVersions::status($s->version, $selectedSummary['newest'] ?? null, $selectedSummary['minimum'] ?? null),
                    'path' => $s->path,
                    'first_seen_at' => $s->first_seen_at->toIso8601String(),
                ]),
            'changes' => Event::with('computer:id,hostname')
                ->whereIn('type', ['install.detected', 'install.updated', 'install.removed'])
                ->when($selected !== '', fn ($q) => $q->where('data->name', $selected))
                ->latest('occurred_at')
                ->limit(25)
                ->get()
                ->map(fn (Event $e) => [
                    'id' => $e->id,
                    'type' => $e->type,
                    'name' => $e->data['name'] ?? null,
                    'version' => $e->data['version'] ?? null,
                    'previous_version' => $e->data['previous_version'] ?? null,
                    'approved' => $e->data['approved'] ?? null,
                    'path' => $e->path,
                    'occurred_at' => $e->occurred_at->toIso8601String(),
                    'computer' => ['id' => $e->computer->id, 'hostname' => $e->computer->hostname],
                ]),
            'reporting' => DB::table('computers')->whereNotNull('inventory_at')->count(),
        ]);
    }

    public function minimum(Request $request): RedirectResponse
    {
        $this->authorize('manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'min_version' => ['nullable', 'string', 'max:64', 'regex:/^\d+(\.\d+)*$/'],
        ]);

        if (blank($data['min_version'] ?? null)) {
            SoftwareMinimum::where('name', $data['name'])->delete();
            AuditLog::record('software.minimum_cleared', null, ['name' => $data['name']]);
            Inertia::flash('toast', ['type' => 'success', 'message' => "No minimum version for {$data['name']}"]);
        } else {
            SoftwareMinimum::updateOrCreate(['name' => $data['name']], ['min_version' => $data['min_version'], 'created_by' => $request->user()?->id]);
            AuditLog::record('software.minimum_set', null, ['name' => $data['name'], 'min_version' => $data['min_version']]);
            Inertia::flash('toast', ['type' => 'success', 'message' => "{$data['name']} must be {$data['min_version']} or newer"]);
        }

        return back();
    }
}
