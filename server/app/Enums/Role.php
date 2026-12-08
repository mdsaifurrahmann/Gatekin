<?php

namespace App\Enums;

enum Role: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Approver = 'approver';
    case Auditor = 'auditor';

    public function canApprove(): bool
    {
        return $this !== self::Auditor;
    }

    public function canManage(): bool
    {
        return in_array($this, [self::Owner, self::Admin], true);
    }
}
