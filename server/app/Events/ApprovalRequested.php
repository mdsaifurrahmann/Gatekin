<?php

namespace App\Events;

use App\Models\ApprovalRequest;
use Illuminate\Foundation\Events\Dispatchable;

class ApprovalRequested
{
    use Dispatchable;

    public function __construct(public ApprovalRequest $request) {}
}
