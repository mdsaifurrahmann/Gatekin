<?php

namespace App\Http\Controllers\Agent;

use App\Enums\RequestStatus;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use App\Services\PolicyBundler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    public function __invoke(Request $request, PolicyBundler $bundler): JsonResponse
    {
        /** @var Computer $computer */
        $computer = $request->attributes->get('computer');

        $data = $request->validate([
            'hostname' => ['nullable', 'string', 'max:255'],
            'os_version' => ['nullable', 'string', 'max:64'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'mode' => ['nullable', 'string', 'max:16'],
            'policy_hash' => ['nullable', 'string', 'max:64'],
            'logged_in_user' => ['nullable', 'string', 'max:255'],
            'requests' => ['array', 'max:200'],
            'requests.*' => ['uuid'],
        ]);

        $computer->fill([
            'hostname' => $data['hostname'] ?? $computer->hostname,
            'os_version' => $data['os_version'] ?? $computer->os_version,
            'agent_version' => $data['agent_version'] ?? $computer->agent_version,
            'reported_mode' => $data['mode'] ?? null,
            'policy_hash' => $data['policy_hash'] ?? null,
            'logged_in_user' => $data['logged_in_user'] ?? null,
            'last_ip' => $request->ip(),
            'last_seen_at' => now(),
        ])->save();

        $bundle = $bundler->build($computer);
        $fastPoll = $computer->fast_poll_until?->isFuture() ?? false;

        $decisions = ApprovalRequest::query()
            ->where('computer_id', $computer->id)
            ->whereIn('uuid', $data['requests'] ?? [])
            ->where('status', '!=', RequestStatus::Pending)
            ->get()
            ->map(fn (ApprovalRequest $r) => [
                'id' => $r->uuid,
                'status' => $r->status->value,
                'note' => $r->decision_note,
            ]);

        return response()->json([
            'server_time' => now()->utc()->toIso8601ZuluString(),
            'poll_interval' => $fastPoll ? config('gatekin.fast_poll_interval') : config('gatekin.poll_interval'),
            'policy' => $bundle['hash'] === ($data['policy_hash'] ?? null) ? null : $bundle,
            'policy_hash' => $bundle['hash'],
            'requests' => $decisions,
            'commands' => [],
        ]);
    }
}
