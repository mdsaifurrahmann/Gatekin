<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A signed agent binary that agents on its platform update to.
 *
 * @property int $id
 * @property string $version
 * @property string $platform
 * @property string $sha256
 * @property string $signature
 * @property int $size
 * @property string $path
 * @property bool $active
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['version', 'platform', 'sha256', 'signature', 'size', 'path', 'active'])]
class AgentRelease extends Model
{
    public const PLATFORMS = ['macos-aarch64', 'macos-x86_64', 'windows-x86_64'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'size' => 'integer'];
    }

    /** The exact bytes the release key signs. */
    public static function message(string $version, string $platform, string $sha256): string
    {
        return "gatekin-release\n{$version}\n{$platform}\n{$sha256}";
    }

    /** The newest active release for a platform that is newer than $current. */
    public static function updateFor(?string $platform, ?string $current): ?self
    {
        if ($platform === null || $current === null) {
            return null;
        }

        return self::query()
            ->where('platform', $platform)
            ->where('active', true)
            ->get()
            ->filter(fn (self $r) => version_compare($r->version, $current, '>'))
            ->sort(fn (self $a, self $b) => version_compare($b->version, $a->version))
            ->first();
    }
}
