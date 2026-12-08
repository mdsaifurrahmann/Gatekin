<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int $computer_id
 * @property string $type
 * @property string|null $action
 * @property string $severity
 * @property CarbonImmutable $occurred_at
 * @property string|null $username
 * @property string|null $path
 * @property string|null $sha256
 * @property string|null $publisher
 * @property array<string, mixed>|null $data
 * @property-read Computer $computer
 */
#[Fillable(['uuid', 'computer_id', 'type', 'action', 'severity', 'occurred_at', 'username', 'path', 'sha256', 'publisher', 'data'])]
class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory, MassPrunable;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'data' => 'array',
        ];
    }

    /** @return BelongsTo<Computer, $this> */
    public function computer(): BelongsTo
    {
        return $this->belongsTo(Computer::class);
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('occurred_at', '<', now()->subDays((int) config('gatekin.event_retention_days')));
    }
}
