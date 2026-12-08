<?php

namespace App\Http\Controllers\Agent;

use App\Actions\AutoApproveRequest;
use App\Enums\RequestStatus;
use App\Events\ApprovalRequested;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApprovalRequestController extends Controller
{
    public function store(Request $request, AutoApproveRequest $autoApprove): JsonResponse
    {
        /** @var Computer $computer */
        $computer = $request->attributes->get('computer');

        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'username' => ['nullable', 'string', 'max:255'],
            'path' => ['required', 'string', 'max:1024'],
            'sha256' => ['required', 'string', 'size:64'],
            'publisher' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $existing = ApprovalRequest::query()
            ->where('computer_id', $computer->id)
            ->where('sha256', strtolower($data['sha256']))
            ->where('status', RequestStatus::Pending)
            ->first();

        $approval = $existing ?? ApprovalRequest::firstOrCreate(['uuid' => $data['uuid']], [
            'computer_id' => $computer->id,
            'username' => $data['username'] ?? null,
            'file_name' => basename(str_replace('\\', '/', $data['path'])),
            'path' => $data['path'],
            'sha256' => strtolower($data['sha256']),
            'publisher' => $data['publisher'] ?? null,
            'reason' => $data['reason'] ?? null,
            'status' => RequestStatus::Pending,
        ]);

        $computer->update(['fast_poll_until' => now()->addMinutes((int) config('gatekin.fast_poll_minutes'))]);

        if ($approval->wasRecentlyCreated && ! $autoApprove($approval)) {
            ApprovalRequested::dispatch($approval);
        }
        $approval->refresh();

        return response()->json($this->present($approval), $approval->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        /** @var Computer $computer */
        $computer = $request->attributes->get('computer');

        $approval = ApprovalRequest::where('computer_id', $computer->id)->where('uuid', $uuid)->firstOrFail();

        return response()->json($this->present($approval));
    }

    /** @return array<string, mixed> */
    private function present(ApprovalRequest $approval): array
    {
        return [
            'id' => $approval->uuid,
            'status' => ($approval->status ?? RequestStatus::Pending)->value,
            'note' => $approval->decision_note,
        ];
    }
}
