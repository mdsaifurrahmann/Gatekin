<?php

namespace App\Enums;

enum StorageMode: string
{
    case Allow = 'allow';
    case ReadOnly = 'read_only';
    case Block = 'block';

    public function label(): string
    {
        return match ($this) {
            self::Allow => 'Allow',
            self::ReadOnly => 'Read-only',
            self::Block => 'Block',
        };
    }
}
