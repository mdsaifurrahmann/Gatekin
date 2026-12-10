<?php

namespace App\Support;

use App\Models\Software;
use App\Models\SoftwareMinimum;

/**
 * Flags installs that are behind: older than the newest version seen in the
 * fleet, or below the minimum IT set for the app.
 */
final class SoftwareVersions
{
    /**
     * @param  array<int, string>  $names
     * @return array<string, array{newest: ?string, minimum: ?string, behind: int, below_minimum: int}>
     */
    public static function summarize(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $minimums = SoftwareMinimum::whereIn('name', $names)->pluck('min_version', 'name');
        $installs = Software::query()
            ->whereIn('name', $names)
            ->whereNotNull('version')
            ->get(['name', 'version', 'computer_id'])
            ->groupBy('name');

        $out = [];
        foreach ($names as $name) {
            $versions = ($installs[$name] ?? collect())->pluck('version')->filter(fn ($v) => self::comparable((string) $v));
            $newest = $versions->reduce(fn (?string $carry, string $v) => $carry === null || version_compare($v, $carry, '>') ? $v : $carry);
            $minimum = $minimums[$name] ?? null;
            $out[$name] = [
                'newest' => $newest,
                'minimum' => $minimum,
                'behind' => $newest === null ? 0 : $versions->filter(fn (string $v) => version_compare($v, $newest, '<'))->count(),
                'below_minimum' => $minimum === null ? 0 : $versions->filter(fn (string $v) => version_compare($v, $minimum, '<'))->count(),
            ];
        }

        return $out;
    }

    /** Only dotted numeric versions compare meaningfully, such as 124.0.6367.91. */
    public static function comparable(?string $version): bool
    {
        return $version !== null && preg_match('/^\d+(\.\d+)*/', $version) === 1;
    }

    /** behind | below_minimum | null for one installed version. */
    public static function status(?string $version, ?string $newest, ?string $minimum): ?string
    {
        if (! self::comparable($version)) {
            return null;
        }
        if ($minimum !== null && version_compare((string) $version, $minimum, '<')) {
            return 'below_minimum';
        }
        if ($newest !== null && version_compare((string) $version, $newest, '<')) {
            return 'behind';
        }

        return null;
    }
}
