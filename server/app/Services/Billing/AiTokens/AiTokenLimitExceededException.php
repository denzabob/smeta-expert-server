<?php

declare(strict_types=1);

namespace App\Services\Billing\AiTokens;

use RuntimeException;

/** The requested reservation does not fit into the remaining monthly limit. */
final class AiTokenLimitExceededException extends RuntimeException
{
    public function __construct(
        public readonly int $requestedTokens,
        public readonly AiTokenBalance $balance,
    ) {
        parent::__construct('Недостаточно AI-токенов в этом месяце.');
    }
}
