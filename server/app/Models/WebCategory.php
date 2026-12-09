<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A web category blocked for one group, or for every computer when group_id is null.
 *
 * @property int $id
 * @property int|null $group_id
 * @property string $category
 * @property int|null $created_by
 * @property-read Group|null $group
 */
#[Fillable(['group_id', 'category', 'created_by'])]
class WebCategory extends Model
{
    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
