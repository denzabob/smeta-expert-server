<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use RuntimeException;

/** A recognition failure with a stable code and a message that may be shown to the user. */
final class PriceExtractionException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }
}
