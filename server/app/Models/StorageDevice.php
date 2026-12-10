<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A USB or SD storage device that is always allowed, for one group or for every computer when group_id is null.
 *
 * @property int $id
 * @property int|null $group_id
 * @property string $device_id
 * @property string $name
 * @property int|null $approved_by
 * @property-read Group|null $group
 * @property-read User|null $approver
 */
#[Fillable(['group_id', 'device_id', 'name', 'approved_by'])]
class StorageDevice extends Model
{
    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @param  Builder<StorageDevice>  $query
     * @return Builder<StorageDevice>
     */
    public function scopeApplyingTo(Builder $query, Computer $computer): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('group_id')->orWhere('group_id', $computer->group_id));
    }
}
