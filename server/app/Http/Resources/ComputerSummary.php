<?php

namespace App\Http\Resources;

use App\Models\Computer;

final class ComputerSummary
{
    /** @return array<string, mixed> */
    public static function make(Computer $computer): array
    {
        return [
            'id' => $computer->id,
            'uuid' => $computer->uuid,
            'hostname' => $computer->hostname,
            'os' => $computer->os,
            'os_version' => $computer->os_version,
            'agent_version' => $computer->agent_version,
            'group' => ['id' => $computer->group->id, 'name' => $computer->group->name],
            'mode' => $computer->effectiveMode()->value,
            'mode_override' => $computer->mode?->value,
            'mode_until' => $computer->mode_until?->toIso8601String(),
            'status' => $computer->status(),
            'logged_in_user' => $computer->logged_in_user,
            'last_seen_at' => $computer->last_seen_at?->toIso8601String(),
        ];
    }
}
