<?php

namespace App\Models;

use App\Enums\AlertType;
use App\Jobs\AlertTeam;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property AlertType $type
 * @property string $key
 * @property int|null $computer_id
 * @property string $title
 * @property string $body
 * @property CarbonImmutable|null $acknowledged_at
 * @property int|null $acknowledged_by
 * @property CarbonImmutable|null $resolved_at
 * @property int|null $resolved_by
 * @property CarbonImmutable|null $created_at
 * @property-read Computer|null $computer
 * @property-read User|null $acknowledger
 */
#[Fillable(['type', 'key', 'computer_id', 'title', 'body', 'acknowledged_at', 'acknowledged_by', 'resolved_at', 'resolved_by'])]
class Alert extends Model
{
    protected function casts(): array
    {
        return [
            'type' => AlertType::class,
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public static function raise(AlertType $type, string $key, ?Computer $computer, string $title, string $body): ?self
    {
        if (self::open()->where('key', $key)->exists()) {
            return null;
        }

        $alert = self::create([
            'type' => $type,
            'key' => $key,
            'computer_id' => $computer?->id,
            'title' => $title,
            'body' => $body,
        ]);

        if ($type->notifies()) {
            AlertTeam::dispatchAfterResponse(
                $title,
                $body,
                $computer ? route('computers.show', $computer) : route('dashboard'),
                $key,
            );
        }

        return $alert;
    }

    public static function resolveKey(string $key): void
    {
        self::open()->where('key', $key)->update(['resolved_at' => now()]);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    /** @return BelongsTo<Computer, $this> */
    public function computer(): BelongsTo
    {
        return $this->belongsTo(Computer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
