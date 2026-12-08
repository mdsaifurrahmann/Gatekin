<?php

namespace App\Actions;

use App\Enums\DecisionDuration;
use App\Enums\PolicyScope;
use App\Jobs\CheckReputation;
use App\Models\ApprovalRequest;
use App\Support\Catalog;

class AutoApproveRequest
{
    public function __construct(private DecideApprovalRequest $decide) {}

    public function __invoke(ApprovalRequest $request): bool
    {
        $apps = Catalog::match($request->publisher);
        if (! $request->computer->group->auto_approve_catalog || $apps === []) {
            return false;
        }

        if (CheckReputation::enabled()) {
            (new CheckReputation($request->sha256))->handle();
            $reputation = $request->load('reputation')->reputation;
            if ($reputation !== null && $reputation->malicious + $reputation->suspicious > 0) {
                return false;
            }
        }

        $this->decide->approve(
            $request,
            null,
            PolicyScope::Group,
            DecisionDuration::Always,
            "Approved automatically: {$apps[0]} is in the catalog.",
            byPublisher: true,
        );

        return true;
    }
}
