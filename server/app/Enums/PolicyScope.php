<?php

namespace App\Enums;

enum PolicyScope: string
{
    case Global = 'global';
    case Group = 'group';
    case Computer = 'computer';

    public function rank(): int
    {
        return match ($this) {
            self::Computer => 0,
            self::Group => 1,
            self::Global => 2,
        };
    }
}
