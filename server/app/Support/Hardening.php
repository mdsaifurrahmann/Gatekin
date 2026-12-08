<?php

namespace App\Support;

class Hardening
{
    public const CHECKS = ['firewall', 'disk_encryption', 'app_protection', 'system_integrity', 'user_is_admin'];

    /** @return array<string, array{label: string, mac: string, windows: string, good: bool}> */
    public static function definitions(): array
    {
        return [
            'firewall' => ['label' => 'Firewall', 'mac' => 'macOS firewall', 'windows' => 'Windows Firewall, all profiles', 'good' => true],
            'disk_encryption' => ['label' => 'Disk encryption', 'mac' => 'FileVault', 'windows' => 'BitLocker on C:', 'good' => true],
            'app_protection' => ['label' => 'App protection', 'mac' => 'Gatekeeper', 'windows' => 'SmartScreen', 'good' => true],
            'system_integrity' => ['label' => 'System protection', 'mac' => 'System Integrity Protection', 'windows' => 'Defender real-time protection', 'good' => true],
            'user_is_admin' => ['label' => 'Standard user', 'mac' => 'Signed-in user is not an admin', 'windows' => 'Signed-in user is not an admin', 'good' => false],
        ];
    }

    /**
     * @param  array<string, bool>|null  $raw
     * @return array<string, bool|null> true when the check passes
     */
    public static function results(?array $raw): array
    {
        $results = [];
        foreach (self::definitions() as $key => $def) {
            $results[$key] = isset($raw[$key]) ? $raw[$key] === $def['good'] : null;
        }

        return $results;
    }
}
