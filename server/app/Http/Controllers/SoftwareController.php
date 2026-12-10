<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Software;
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

        return Inertia::render('software/index', [
            'apps' => $apps,
            'filters' => ['search' => $search, 'name' => $selected],
            'installs' => $selected === '' ? [] : Software::with('computer:id,hostname,os')
                ->where('name', $selected)
                ->orderByDesc('version')
                ->get()
                ->map(fn (Software $s) => [
                    'computer' => ['id' => $s->computer->id, 'hostname' => $s->computer->hostname, 'os' => $s->computer->os],
                    'version' => $s->version,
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
}
