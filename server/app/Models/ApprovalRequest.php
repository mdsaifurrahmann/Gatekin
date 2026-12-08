<?php

namespace App\Models;

use App\Enums\DecisionDuration;
use App\Enums\PolicyScope;
use App\Enums\RequestStatus;
use Carbon\CarbonImmutable;
use Database\Factories\ApprovalRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int $computer_id
 * @property string|null $username
 * @property string $file_name
 * @property string $path
 * @property string $sha256
 * @property string|null $publisher
 * @property string|null $reason
 * @property RequestStatus $status
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property PolicyScope|null $decision_scope
 * @property DecisionDuration|null $decision_duration
 * @property string|null $decision_note
 * @property int|null $policy_id
 * @property CarbonImmutable $created_at
 * @property-read Computer $computer
 * @property-read User|null $decider
 * @property-read HashReputation|null $reputation
 */
#[Fillable(['uuid', 'computer_id', 'username', 'file_name', 'path', 'sha256', 'publisher', 'reason', 'status', 'decided_by', 'decided_at', 'decision_scope', 'decision_duration', 'decision_note', 'policy_id'])]
class ApprovalRequest extends Model
{
    /** @use HasFactory<ApprovalRequestFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => RequestStatus::class,
            'decided_at' => 'datetime',
            'decision_scope' => PolicyScope::class,
            'decision_duration' => DecisionDuration::class,
        ];
    }

    /** @return BelongsTo<Computer, $this> */
    public function computer(): BelongsTo
    {
        return $this->belongsTo(Computer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<Policy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(Policy::class);
    }

    /** @return BelongsTo<HashReputation, $this> */
    public function reputation(): BelongsTo
    {
        return $this->belongsTo(HashReputation::class, 'sha256', 'sha256');
    }
}
