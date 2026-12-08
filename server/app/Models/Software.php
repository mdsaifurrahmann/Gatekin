<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $computer_id
 * @property string $key
 * @property string $name
 * @property string|null $version
 * @property string|null $publisher
 * @property string|null $bundle_id
 * @property string|null $path
 * @property CarbonImmutable $first_seen_at
 * @property CarbonImmutable $last_seen_at
 * @property-read Computer $computer
 */
#[Fillable(['computer_id', 'key', 'name', 'version', 'publisher', 'bundle_id', 'path', 'first_seen_at', 'last_seen_at'])]
class Software extends Model
{
    public $timestamps = false;

    protected $table = 'software';

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    /** @return BelongsTo<Computer, $this> */
    public function computer(): BelongsTo
    {
        return $this->belongsTo(Computer::class);
    }
}
