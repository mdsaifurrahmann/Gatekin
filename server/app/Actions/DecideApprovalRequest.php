<?php

namespace App\Actions;

use App\Enums\DecisionDuration;
use App\Enums\PolicyEffect;
use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use App\Enums\RequestStatus;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\Policy;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class DecideApprovalRequest
{
    public function approve(ApprovalRequest $request, User $user, PolicyScope $scope, DecisionDuration $duration, ?string $note = null): Policy
    {
        $this->ensurePending($request);

        return DB::transaction(function () use ($request, $user, $scope, $duration, $note) {
            $computer = $request->computer;

            $policy = Policy::create([
                'name' => $request->file_name,
                'scope' => $scope,
                'group_id' => $scope === PolicyScope::Group ? $computer->group_id : null,
                'computer_id' => $scope === PolicyScope::Computer ? $computer->id : null,
                'matcher' => PolicyMatcher::Sha256,
                'value' => $request->sha256,
                'effect' => PolicyEffect::Allow,
                'priority' => 100,
                'expires_at' => $duration->expiresAt(now()),
                'notes' => "Approved from request by {$request->username} on {$computer->hostname}",
                'created_by' => $user->id,
            ]);

            $this->siblings($request, $scope)->each(fn (ApprovalRequest $r) => $this->close($r, RequestStatus::Approved, $user, $scope, $duration, $note, $policy));

            AuditLog::record('request.approved', $request, [
                'scope' => $scope->value,
                'duration' => $duration->value,
                'policy_id' => $policy->id,
            ]);

            return $policy;
        });
    }

    public function reject(ApprovalRequest $request, User $user, ?string $note = null): void
    {
        $this->ensurePending($request);

        $this->close($request, RequestStatus::Rejected, $user, null, null, $note, null);

        AuditLog::record('request.rejected', $request, ['note' => $note]);
    }

    /** @return Collection<int, ApprovalRequest> */
    private function siblings(ApprovalRequest $request, PolicyScope $scope): Collection
    {
        return ApprovalRequest::query()
            ->with('computer')
            ->where('sha256', $request->sha256)
            ->where('status', RequestStatus::Pending)
            ->when($scope === PolicyScope::Computer, fn ($q) => $q->where('computer_id', $request->computer_id))
            ->when($scope === PolicyScope::Group, fn ($q) => $q->whereHas('computer', fn ($c) => $c->where('group_id', $request->computer->group_id)))
            ->get();
    }

    private function close(ApprovalRequest $request, RequestStatus $status, User $user, ?PolicyScope $scope, ?DecisionDuration $duration, ?string $note, ?Policy $policy): void
    {
        $request->update([
            'status' => $status,
            'decided_by' => $user->id,
            'decided_at' => now(),
            'decision_scope' => $scope,
            'decision_duration' => $duration,
            'decision_note' => $note,
            'policy_id' => $policy?->id,
        ]);
    }

    private function ensurePending(ApprovalRequest $request): void
    {
        if ($request->status !== RequestStatus::Pending) {
            throw new InvalidArgumentException('This request has already been decided.');
        }
    }
}
