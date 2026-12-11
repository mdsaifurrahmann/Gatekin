<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Windows program cut off from the network by firewall rules.
 *
 * @property int $id
 * @property string $name
 * @property string $program
 * @property int|null $group_id
 */
#[Fillable(['name', 'program', 'group_id', 'created_by'])]
class NetworkBlock extends Model
{
    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @param  Builder<NetworkBlock>  $query */
    public function scopeApplyingTo(Builder $query, Computer $computer): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('group_id')->orWhere('group_id', $computer->group_id));
    }
}
