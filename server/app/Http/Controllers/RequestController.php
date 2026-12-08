<?php

namespace App\Http\Controllers;

use App\Actions\DecideApprovalRequest;
use App\Enums\DecisionDuration;
use App\Enums\PolicyScope;
use App\Enums\RequestStatus;
use App\Models\ApprovalRequest;
use App\Support\Catalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RequestController extends Controller
{
    public function index(Request $request): Response
    {
        $status = RequestStatus::tryFrom((string) $request->query('status')) ?? RequestStatus::Pending;

        return Inertia::render('requests/index', [
            'status' => $status->value,
            'counts' => ApprovalRequest::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
            'requests' => ApprovalRequest::with(['computer.group', 'decider', 'reputation'])
                ->where('status', $status)
                ->orderBy($status === RequestStatus::Pending ? 'created_at' : 'decided_at', $status === RequestStatus::Pending ? 'asc' : 'desc')
                ->limit(200)
                ->get()
                ->map(fn (ApprovalRequest $r) => self::present($r)),
        ]);
    }

    public function approve(Request $request, ApprovalRequest $approvalRequest, DecideApprovalRequest $decide): RedirectResponse
    {
        $this->authorize('approve');

        $data = $request->validate([
            'scope' => ['required', Rule::enum(PolicyScope::class)],
            'duration' => ['required', Rule::enum(DecisionDuration::class)],
            'note' => ['nullable', 'string', 'max:255'],
            'match' => ['nullable', 'in:file,publisher'],
        ]);

        abort_if($approvalRequest->status !== RequestStatus::Pending, 409, 'Already decided.');
        $byPublisher = ($data['match'] ?? 'file') === 'publisher';
        abort_if($byPublisher && blank($approvalRequest->publisher), 422, 'This file is not signed.');

        $decide->approve($approvalRequest, $request->user(), PolicyScope::from($data['scope']), DecisionDuration::from($data['duration']), $data['note'] ?? null, $byPublisher);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Approved {$approvalRequest->file_name}"]);

        return back();
    }

    public function reject(Request $request, ApprovalRequest $approvalRequest, DecideApprovalRequest $decide): RedirectResponse
    {
        $this->authorize('approve');

        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        abort_if($approvalRequest->status !== RequestStatus::Pending, 409, 'Already decided.');

        $decide->reject($approvalRequest, $request->user(), $data['note'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Rejected {$approvalRequest->file_name}"]);

        return back();
    }

    /** @return array<string, mixed> */
    public static function present(ApprovalRequest $r): array
    {
        return [
            'id' => $r->id,
            'file_name' => $r->file_name,
            'path' => $r->path,
            'sha256' => $r->sha256,
            'publisher' => $r->publisher,
            'reason' => $r->reason,
            'username' => $r->username,
            'status' => $r->status->value,
            'computer' => ['id' => $r->computer->id, 'hostname' => $r->computer->hostname, 'os' => $r->computer->os, 'group' => $r->computer->group->name],
            'created_at' => $r->created_at->toIso8601String(),
            'decided_at' => $r->decided_at?->toIso8601String(),
            'decided_by' => $r->decider->name ?? ($r->decided_at ? 'Gatekin' : null),
            'decision_scope' => $r->decision_scope?->value,
            'decision_duration' => $r->decision_duration?->value,
            'decision_note' => $r->decision_note,
            'catalog' => Catalog::match($r->publisher),
            'reputation' => $r->relationLoaded('reputation') ? $r->reputation?->present() : null,
        ];
    }
}
