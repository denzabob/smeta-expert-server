<?php

namespace App\Support\Url;

/**
 * A URL that passed the guard, with the addresses it was checked against. The request
 * must connect to these addresses, otherwise the check can be bypassed by changing DNS.
 */
final class PublicUrl
{
    /**
     * @param array<int, string> $addresses
     */
    public function __construct(
        public readonly string $url,
        public readonly string $host,
        public readonly int $port,
        public readonly array $addresses,
    ) {}
}
