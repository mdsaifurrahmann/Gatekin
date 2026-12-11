<?php

namespace App\Models;

use App\Enums\ProtectionMode;
use App\Enums\StorageMode;
use App\Enums\WdacMode;
use Carbon\CarbonImmutable;
use Database\Factories\GroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property ProtectionMode $mode
 * @property CarbonImmutable|null $learning_until
 * @property bool $auto_approve_catalog
 * @property StorageMode $storage_mode
 * @property WdacMode $wdac_mode
 */
#[Fillable(['name', 'description', 'mode', 'learning_until', 'auto_approve_catalog', 'storage_mode', 'wdac_mode'])]
class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['storage_mode' => 'allow', 'wdac_mode' => 'off'];

    protected function casts(): array
    {
        return [
            'auto_approve_catalog' => 'boolean',
            'mode' => ProtectionMode::class,
            'storage_mode' => StorageMode::class,
            'wdac_mode' => WdacMode::class,
            'learning_until' => 'datetime',
        ];
    }

    /** @return HasMany<Computer, $this> */
    public function computers(): HasMany
    {
        return $this->hasMany(Computer::class);
    }

    /** @return HasMany<EnrollmentToken, $this> */
    public function enrollmentTokens(): HasMany
    {
        return $this->hasMany(EnrollmentToken::class);
    }

    /** @return HasMany<Policy, $this> */
    public function policies(): HasMany
    {
        return $this->hasMany(Policy::class);
    }
}
