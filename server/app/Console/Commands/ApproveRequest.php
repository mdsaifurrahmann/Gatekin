<?php

namespace App\Console\Commands;

use App\Actions\DecideApprovalRequest;
use App\Enums\DecisionDuration;
use App\Enums\PolicyScope;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Models\ApprovalRequest;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gatekin:approve {request? : Request UUID, defaults to the newest pending one} {--reject : Reject instead of approve} {--scope=computer : computer, group or global} {--duration=always : 1h, 1d, 7d or always} {--user= : Email of the approver, defaults to the first owner} {--note=}')]
#[Description('Approve or reject an approval request from the command line')]
class ApproveRequest extends Command
{
    public function handle(DecideApprovalRequest $decide): int
    {
        $request = ApprovalRequest::query()
            ->where('status', RequestStatus::Pending)
            ->when($this->argument('request'), fn ($q, $uuid) => $q->where('uuid', $uuid))
            ->latest('id')
            ->first();

        $user = $this->option('user')
            ? User::where('email', $this->option('user'))->first()
            : User::where('role', Role::Owner)->oldest('id')->first();

        $scope = PolicyScope::tryFrom((string) $this->option('scope'));
        $duration = DecisionDuration::tryFrom((string) $this->option('duration'));

        if (! $request || ! $user || ! $scope || ! $duration) {
            $this->components->error(match (true) {
                ! $request => 'No pending request found.',
                ! $user => 'No approver found. Pass --user with an existing email.',
                default => 'Invalid --scope or --duration.',
            });

            return self::FAILURE;
        }

        $note = $this->option('note') ? (string) $this->option('note') : null;

        if ($this->option('reject')) {
            $decide->reject($request, $user, $note);
            $this->components->info("Rejected {$request->file_name} ({$request->uuid}).");
        } else {
            $decide->approve($request, $user, $scope, $duration, $note);
            $this->components->info("Approved {$request->file_name} ({$request->uuid}) for {$scope->value}, {$duration->value}.");
        }

        return self::SUCCESS;
    }
}
