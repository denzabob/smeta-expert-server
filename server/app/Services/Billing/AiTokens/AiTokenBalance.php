<?php

declare(strict_types=1);

namespace App\Services\Billing\AiTokens;

use Carbon\CarbonImmutable;

/**
 * A user's AI token balance for one calendar month. A null limit means unlimited.
 */
final class AiTokenBalance
{
    public function __construct(
        public readonly string $planCode,
        public readonly ?int $limit,
        public readonly int $used,
        public readonly int $reserved,
        public readonly CarbonImmutable $periodStart,
    ) {}

    public function isUnlimited(): bool
    {
        return $this->limit === null;
    }

    /** Tokens that can still be reserved; null when unlimited. */
    public function available(): ?int
    {
        return $this->limit === null ? null : max(0, $this->limit - $this->used - $this->reserved);
    }

    public function toArray(): array
    {
        return [
            'plan_code' => $this->planCode,
            'unlimited' => $this->isUnlimited(),
            'limit' => $this->limit,
            'used' => $this->used,
            'reserved' => $this->reserved,
            'available' => $this->available(),
            'period_start' => $this->periodStart->toDateString(),
            'period_end' => $this->periodStart->endOfMonth()->toDateString(),
        ];
    }
}
