<?php

namespace App\Enums;

enum AlertType: string
{
    case Tamper = 'tamper';
    case PolicyMismatch = 'policy_mismatch';
    case Preset = 'preset';
    case Offline = 'offline';
    case BlockSpike = 'block_spike';

    public function label(): string
    {
        return match ($this) {
            self::Tamper => 'Tamper',
            self::PolicyMismatch => 'Policy mismatch',
            self::Preset => 'Risky software',
            self::Offline => 'Offline',
            self::BlockSpike => 'Block spike',
        };
    }

    public function notifies(): bool
    {
        return (bool) config("gatekin.alerts.notify.{$this->value}", true);
    }
}
