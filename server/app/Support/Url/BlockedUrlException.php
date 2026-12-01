<?php

namespace App\Support\Url;

use RuntimeException;

/**
 * The server refused to load an address. `reason` is for logs; it must not be shown
 * to users because it tells what exists inside the network.
 */
final class BlockedUrlException extends RuntimeException
{
    public function __construct(public readonly string $reason, ?\Throwable $previous = null)
    {
        parent::__construct('URL is not allowed: ' . $reason, 0, $previous);
    }
}
