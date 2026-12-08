<?php

namespace App\Http\Controllers;

use App\Enums\RequestStatus;
use App\Http\Resources\ComputerSummary;
use App\Models\Alert;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use App\Models\Event;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(): Response
    {
        $computers = Computer::with('group')->get();
        $since = now()->subDay();

        $blocked = Event::query()->where('action', 'blocked')->where('occurred_at', '>=', $since);

        $hours = collect(range(23, 0))->map(fn (int $h) => now()->subHours($h)->startOfHour());
        $bindings = $hours->reverse()->flatMap(fn ($hour, int $i) => [$hour->toDateTimeString(), $i])->all();
        $counts = (clone $blocked)
            ->where('occurred_at', '>=', $hours->first())
            ->selectRaw('CASE '.str_repeat('WHEN occurred_at >= ? THEN ? ', 24).'END as bucket, COUNT(*) as total', $bindings)
            ->groupBy('bucket')
            ->toBase()
            ->pluck('total', 'bucket');

        $timeline = $hours->map(fn ($hour, int $i) => [
            'hour' => $hour->toIso8601String(),
            'blocked' => (int) ($counts[$i] ?? 0),
        ])->values();

        return Inertia::render('dashboard', [
            'stats' => [
                'computers' => $computers->count(),
                'online' => $computers->filter->isOnline()->count(),
                'secure' => $computers->filter(fn (Computer $c) => $c->effectiveMode()->value === 'secure')->count(),
                'pending' => ApprovalRequest::where('status', RequestStatus::Pending)->count(),
                'blocked_24h' => (clone $blocked)->count(),
            ],
            'alerts' => Alert::open()->with('acknowledger:id,name')->latest()->limit(20)->get()
                ->map(fn (Alert $a) => AlertController::present($a)),
            'timeline' => $timeline,
            'topBlocked' => (clone $blocked)
                ->select('sha256', DB::raw('MAX(path) as path'), DB::raw('COUNT(*) as hits'), DB::raw('COUNT(DISTINCT computer_id) as computers'))
                ->whereNotNull('sha256')
                ->groupBy('sha256')
                ->orderByDesc('hits')
                ->limit(5)
                ->get(),
            'pending' => ApprovalRequest::with('computer.group')
                ->where('status', RequestStatus::Pending)
                ->latest()
                ->limit(5)
                ->get()
                ->map(fn (ApprovalRequest $r) => RequestController::present($r)),
            'attention' => $computers
                ->filter(fn (Computer $c) => $c->status() !== 'online')
                ->sortByDesc(fn (Computer $c) => $c->status() === 'tamper')
                ->take(6)
                ->map(fn (Computer $c) => ComputerSummary::make($c))
                ->values(),
        ]);
    }
}
