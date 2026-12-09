<?php

namespace App\Models;

use App\Enums\PolicyEffect;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A custom domain allowed or blocked for one group, or for every computer when group_id is null.
 *
 * @property int $id
 * @property int|null $group_id
 * @property string $domain
 * @property PolicyEffect $effect
 * @property int|null $created_by
 * @property-read Group|null $group
 */
#[Fillable(['group_id', 'domain', 'effect', 'created_by'])]
class WebRule extends Model
{
    protected function casts(): array
    {
        return ['effect' => PolicyEffect::class];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * @param  Builder<WebRule>  $query
     * @return Builder<WebRule>
     */
    public function scopeApplyingTo(Builder $query, Computer $computer): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('group_id')->orWhere('group_id', $computer->group_id));
    }
}
