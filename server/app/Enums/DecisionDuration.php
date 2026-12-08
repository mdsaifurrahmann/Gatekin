<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

enum DecisionDuration: string
{
    case Hour = '1h';
    case Day = '1d';
    case Week = '7d';
    case Always = 'always';

    public function expiresAt(CarbonImmutable $from): ?CarbonImmutable
    {
        return match ($this) {
            self::Hour => $from->addHour(),
            self::Day => $from->addDay(),
            self::Week => $from->addDays(7),
            self::Always => null,
        };
    }
}
