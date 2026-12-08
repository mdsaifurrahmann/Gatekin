<?php

namespace App\Enums;

enum ProtectionMode: string
{
    case Learning = 'learning';
    case Monitor = 'monitor';
    case Secure = 'secure';
    case Installation = 'installation';

    public function label(): string
    {
        return match ($this) {
            self::Learning => 'Learning',
            self::Monitor => 'Monitor only',
            self::Secure => 'Secure',
            self::Installation => 'Installation',
        };
    }
}
