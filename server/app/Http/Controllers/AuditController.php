<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditController extends Controller
{
    public function index(Request $request): Response
    {
        $tab = $request->query('tab') === 'admin' ? 'admin' : 'endpoint';

        return Inertia::render('audit/index', [
            'tab' => $tab,
            'filters' => $request->only(['search', 'action', 'type']),
            'events' => $tab === 'endpoint'
                ? $this->events($request)->paginate(50)->withQueryString()->through(fn (Event $e) => self::presentEvent($e))
                : null,
            'logs' => $tab === 'admin'
                ? AuditLog::with('user:id,name')->latest('id')->paginate(50)->withQueryString()->through(fn (AuditLog $l) => [
                    'id' => $l->id,
                    'action' => $l->action,
                    'user' => $l->user->name ?? 'System',
                    'subject' => $l->subject_type ? class_basename($l->subject_type).' #'.$l->subject_id : null,
                    'data' => $l->data,
                    'ip' => $l->ip,
                    'created_at' => $l->created_at?->toIso8601String(),
                ])
                : null,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $query = $this->events($request);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                throw new RuntimeException('Could not open the export stream.');
            }

            fputcsv($out, ['occurred_at', 'computer', 'type', 'action', 'username', 'path', 'sha256', 'publisher']);
            $query->chunk(1000, function ($events) use ($out) {
                foreach ($events as $e) {
                    fputcsv($out, [$e->occurred_at->toIso8601String(), $e->computer->hostname, $e->type, $e->action, $e->username, $e->path, $e->sha256, $e->publisher]);
                }
            });
            fclose($out);
        }, 'gatekin-audit-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** @return Builder<Event> */
    private function events(Request $request): Builder
    {
        $search = trim((string) $request->query('search'));

        return Event::with('computer:id,hostname')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('path', 'like', "%{$search}%")
                ->orWhere('username', 'like', "%{$search}%")
                ->orWhere('sha256', $search)
                ->orWhereHas('computer', fn ($c) => $c->where('hostname', 'like', "%{$search}%"))))
            ->when($request->query('action'), fn ($q, $a) => $q->where('action', $a))
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->latest('occurred_at');
    }

    /** @return array<string, mixed> */
    public static function presentEvent(Event $e, bool $withComputer = true): array
    {
        return [
            'id' => $e->id,
            'type' => $e->type,
            'action' => $e->action,
            'severity' => $e->severity,
            'occurred_at' => $e->occurred_at->toIso8601String(),
            'username' => $e->username,
            'path' => $e->path,
            'sha256' => $e->sha256,
            'publisher' => $e->publisher,
            'computer' => $withComputer ? ['id' => $e->computer->id, 'hostname' => $e->computer->hostname] : null,
        ];
    }
}
