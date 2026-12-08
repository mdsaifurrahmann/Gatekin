<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $sha256
 * @property bool $found
 * @property int $malicious
 * @property int $suspicious
 * @property int $harmless
 * @property int $undetected
 * @property string|null $label
 * @property CarbonImmutable $checked_at
 */
#[Fillable(['sha256', 'found', 'malicious', 'suspicious', 'harmless', 'undetected', 'label', 'checked_at'])]
class HashReputation extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'sha256';

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['found' => 'boolean', 'checked_at' => 'datetime'];
    }

    public function isFresh(): bool
    {
        return $this->checked_at->isAfter(now()->subDays(7));
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'found' => $this->found,
            'malicious' => $this->malicious,
            'suspicious' => $this->suspicious,
            'engines' => $this->malicious + $this->suspicious + $this->harmless + $this->undetected,
            'label' => $this->label,
            'checked_at' => $this->checked_at->toIso8601String(),
        ];
    }
}
