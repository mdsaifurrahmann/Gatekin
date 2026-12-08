<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\EnrollmentTokenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $group_id
 * @property string $name
 * @property string $token_hash
 * @property string $token_prefix
 * @property string|null $token
 * @property int|null $max_uses
 * @property int $uses
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 */
#[Hidden(['token', 'token_hash'])]
#[Fillable(['group_id', 'name', 'token_hash', 'token_prefix', 'token', 'max_uses', 'uses', 'expires_at', 'revoked_at', 'created_by'])]
class EnrollmentToken extends Model
{
    /** @use HasFactory<EnrollmentTokenFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: self, 1: string}
     */
    public static function issue(Group $group, array $attributes = []): array
    {
        $plain = 'gk_'.Str::random(40);

        $token = $group->enrollmentTokens()->create([
            'name' => 'Default',
            ...$attributes,
            'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 10),
            'token' => $plain,
        ]);

        return [$token, $plain];
    }

    public static function findUsable(string $plain): ?self
    {
        $token = self::where('token_hash', hash('sha256', $plain))->first();

        return $token?->isUsable() ? $token : null;
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null
            && ($this->expires_at === null || $this->expires_at->isFuture())
            && ($this->max_uses === null || $this->uses < $this->max_uses);
    }
}
