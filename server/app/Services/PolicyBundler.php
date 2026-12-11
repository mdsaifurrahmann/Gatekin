<?php

namespace App\Services;

use App\Models\Computer;
use App\Models\NetworkBlock;
use App\Models\Policy;
use App\Models\RingfenceRule;
use App\Models\StorageDevice;
use App\Support\PolicySigner;
use App\Support\WebControl;

final class PolicyBundler
{
    public function __construct(private PolicySigner $signer) {}

    /** @return array{payload: string, signature: string, hash: string} */
    public function build(Computer $computer): array
    {
        $payload = $this->payload($computer);

        return [
            'payload' => base64_encode($payload),
            'signature' => base64_encode($this->signer->sign($payload)),
            'hash' => hash('sha256', $payload),
        ];
    }

    public function hash(Computer $computer): string
    {
        return hash('sha256', $this->payload($computer));
    }

    private function payload(Computer $computer): string
    {
        $rules = Policy::query()
            ->active()
            ->applyingTo($computer)
            ->get()
            ->sortBy(fn (Policy $p) => [$p->scope->rank(), $p->priority, $p->effect->value === 'deny' ? 0 : 1, $p->id])
            ->values()
            ->map(fn (Policy $p) => [
                'id' => $p->id,
                'scope' => $p->scope->value,
                'matcher' => $p->matcher->value,
                'value' => $p->value,
                'signer' => $p->signer,
                'effect' => $p->effect->value,
                'expires_at' => $p->expires_at?->utc()->toIso8601ZuluString(),
            ])
            ->all();

        return json_encode([
            'v' => 1,
            'computer' => $computer->uuid,
            'mode' => $computer->effectiveMode()->value,
            'rules' => $rules,
            'web' => ['block' => WebControl::blocklist($computer)],
            'storage' => [
                'mode' => $computer->group->storage_mode->value,
                'allowed' => StorageDevice::query()->applyingTo($computer)->orderBy('device_id')->pluck('device_id')->unique()->values()->all(),
            ],
            'ringfence' => RingfenceRule::query()->applyingTo($computer)->orderBy('id')->get()->map(fn (RingfenceRule $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'parents' => $r->parents,
                'children' => $r->children,
            ])->all(),
            'wdac' => ['mode' => $computer->os === 'windows' ? $computer->group->wdac_mode->value : 'off'],
            'network_block' => $computer->os === 'windows'
                ? NetworkBlock::query()->applyingTo($computer)->orderBy('program')->pluck('program')->unique()->values()->all()
                : [],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
