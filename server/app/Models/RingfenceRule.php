<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trusted parents (such as Word) may not launch these children (such as PowerShell).
 *
 * @property int $id
 * @property string $name
 * @property int|null $group_id
 * @property list<string> $parents
 * @property list<string> $children
 * @property bool $enabled
 */
#[Fillable(['name', 'group_id', 'parents', 'children', 'enabled', 'created_by'])]
class RingfenceRule extends Model
{
    protected function casts(): array
    {
        return ['parents' => 'array', 'children' => 'array', 'enabled' => 'boolean'];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @param  Builder<RingfenceRule>  $query */
    public function scopeApplyingTo(Builder $query, Computer $computer): void
    {
        $query->where('enabled', true)
            ->where(fn (Builder $q) => $q->whereNull('group_id')->orWhere('group_id', $computer->group_id));
    }
}
