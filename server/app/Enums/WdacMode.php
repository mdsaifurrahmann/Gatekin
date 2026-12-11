<?php

namespace App\Enums;

/** Windows App Control under the agent: off, audit only, or enforced by Windows. */
enum WdacMode: string
{
    case Off = 'off';
    case Audit = 'audit';
    case Enforce = 'enforce';

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Off',
            self::Audit => 'Audit',
            self::Enforce => 'Enforce',
        };
    }
}
