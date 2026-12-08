<?php

namespace App\Models;

use App\Enums\ProtectionMode;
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
 */
#[Fillable(['name', 'description', 'mode', 'learning_until', 'auto_approve_catalog'])]
class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'auto_approve_catalog' => 'boolean',
            'mode' => ProtectionMode::class,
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
