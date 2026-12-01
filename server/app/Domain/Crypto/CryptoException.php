<?php

declare(strict_types=1);

namespace App\Domain\Crypto;

use RuntimeException;

final class CryptoException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }
}
