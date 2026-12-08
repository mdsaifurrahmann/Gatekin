<?php

namespace App\Models;

use App\Enums\PolicyEffect;
use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use Carbon\CarbonImmutable;
use Database\Factories\PolicyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $name
 * @property PolicyScope $scope
 * @property int|null $group_id
 * @property int|null $computer_id
 * @property PolicyMatcher $matcher
 * @property string $value
 * @property string|null $signer
 * @property PolicyEffect $effect
 * @property int $priority
 * @property CarbonImmutable|null $expires_at
 * @property string|null $notes
 * @property string|null $preset
 * @property-read Group|null $group
 * @property-read Computer|null $computer
 */
#[Fillable(['name', 'scope', 'group_id', 'computer_id', 'matcher', 'value', 'signer', 'effect', 'priority', 'expires_at', 'notes', 'preset', 'created_by'])]
class Policy extends Model
{
    public const INSTALLATION_NOTE = 'Installed while the computer was in installation mode';

    /** @use HasFactory<PolicyFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'scope' => PolicyScope::class,
            'matcher' => PolicyMatcher::class,
            'effect' => PolicyEffect::class,
            'expires_at' => 'datetime',
        ];
    }

    public static function normalizePublisher(string $value): string
    {
        return trim((string) preg_replace('/^cn=/i', '', trim($value)), ' "');
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Computer, $this> */
    public function computer(): BelongsTo
    {
        return $this->belongsTo(Computer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeApplyingTo(Builder $query, Computer $computer): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('scope', PolicyScope::Global)
            ->orWhere(fn (Builder $q) => $q->where('scope', PolicyScope::Group)->where('group_id', $computer->group_id))
            ->orWhere(fn (Builder $q) => $q->where('scope', PolicyScope::Computer)->where('computer_id', $computer->id)));
    }
}
