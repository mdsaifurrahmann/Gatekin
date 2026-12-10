<?php

namespace App\Models;

use App\Enums\AlertType;
use App\Enums\ProtectionMode;
use Carbon\CarbonImmutable;
use Database\Factories\ComputerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $uuid
 * @property int $group_id
 * @property string $hostname
 * @property string $os
 * @property string|null $os_version
 * @property string|null $arch
 * @property string|null $agent_version
 * @property string $secret
 * @property ProtectionMode|null $mode
 * @property CarbonImmutable|null $mode_until
 * @property string|null $reported_mode
 * @property string|null $policy_hash
 * @property string|null $logged_in_user
 * @property string|null $last_ip
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $fast_poll_until
 * @property string|null $sent_policy_hash
 * @property CarbonImmutable|null $tamper_detected_at
 * @property CarbonImmutable|null $inventory_at
 * @property array<string, bool>|null $hardening
 * @property-read Group $group
 */
#[Fillable(['uuid', 'group_id', 'hostname', 'os', 'os_version', 'arch', 'agent_version', 'secret', 'mode', 'mode_until', 'reported_mode', 'policy_hash', 'sent_policy_hash', 'logged_in_user', 'last_ip', 'last_seen_at', 'inventory_at', 'hardening', 'fast_poll_until', 'tamper_detected_at'])]
#[Hidden(['secret'])]
class Computer extends Model
{
    /** @use HasFactory<ComputerFactory> */
    use HasFactory, SoftDeletes;

    public const int OFFLINE_AFTER_SECONDS = 300;

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'mode' => ProtectionMode::class,
            'mode_until' => 'datetime',
            'last_seen_at' => 'datetime',
            'fast_poll_until' => 'datetime',
            'tamper_detected_at' => 'datetime',
            'inventory_at' => 'datetime',
            'hardening' => 'array',
        ];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return HasMany<Event, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /** @return HasMany<Software, $this> */
    public function software(): HasMany
    {
        return $this->hasMany(Software::class);
    }

    /** @return HasMany<ApprovalRequest, $this> */
    public function approvalRequests(): HasMany
    {
        return $this->hasMany(ApprovalRequest::class);
    }

    public function flagTamper(string $reason, AlertType $type = AlertType::Tamper): void
    {
        $this->forceFill(['tamper_detected_at' => now()])->save();

        Alert::raise($type, "{$type->value}-{$this->id}", $this, "Tamper alert: {$this->hostname}", $reason);
    }

    /** Unlock lengths, in minutes, the agent accepts for a break-glass response. */
    public const UNLOCK_MINUTES = [15, 30, 60, 120, 240];

    /**
     * The response to a break-glass challenge shown by `gatekin unlock`, granting $minutes without enforcement.
     */
    public function unlockResponse(string $challenge, int $minutes): string
    {
        $normalized = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $challenge));
        $hex = strtoupper(substr(hash_hmac('sha256', "gatekin-unlock\n{$normalized}\n{$minutes}", $this->secret), 0, 12));

        return implode('-', str_split($hex, 4));
    }

    public function uninstallCode(): string
    {
        $hex = strtoupper(substr(hash_hmac('sha256', 'gatekin-uninstall', $this->secret), 0, 12));

        return implode('-', str_split($hex, 4));
    }

    public function effectiveMode(): ProtectionMode
    {
        if ($this->mode !== null && ($this->mode_until === null || $this->mode_until->isFuture())) {
            return $this->mode;
        }

        $group = $this->group;

        if ($group->mode === ProtectionMode::Learning && $group->learning_until?->isPast()) {
            return ProtectionMode::Secure;
        }

        return $group->mode;
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->diffInSeconds(now()) < self::OFFLINE_AFTER_SECONDS;
    }

    public function status(): string
    {
        return match (true) {
            $this->tamper_detected_at !== null => 'tamper',
            $this->isOnline() => 'online',
            default => 'offline',
        };
    }
}
