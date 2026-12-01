<?php

declare(strict_types=1);

namespace App\Services\Billing\AiTokens;

use RuntimeException;
use Throwable;

/** The user's limit cannot be determined, so no AI action may start. */
final class AiTokenLimitUnavailableException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('Не удалось проверить лимит AI-токенов.', 0, $previous);
    }
}
