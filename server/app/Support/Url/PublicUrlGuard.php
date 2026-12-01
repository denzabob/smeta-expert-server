<?php

namespace App\Support\Url;

use Closure;

/**
 * Decides whether the server may load an address supplied by a user: only http/https
 * on the standard ports, only host names and addresses of the public internet.
 *
 * Use it for every server-side download of a user-supplied URL. The Python screenshot
 * script applies the same rules in parser/url_guard.py: keep them in step.
 */
class PublicUrlGuard
{
    private const ALLOWED_PORTS = [80, 443];

    private const MAX_URL_LENGTH = 2048;

    /** IPv4 ranges that are not part of the public internet. */
    private const BLOCKED_IPV4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /**
     * Only global unicast IPv6 is public; this excludes loopback, link-local, unique
     * local, multicast and IPv4-mapped addresses. The ranges below are inside it but
     * are special or embed other (possibly private) addresses.
     */
    private const PUBLIC_IPV6 = '2000::/3';

    private const BLOCKED_IPV6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    /**
     * @param (Closure(string): array<int, string>)|null $resolver host name to IP addresses
     */
    public function __construct(private readonly ?Closure $resolver = null) {}

    /**
     * @throws BlockedUrlException
     */
    public function inspect(string $url): PublicUrl
    {
        // Spaces, control characters and backslashes are read differently by different
        // URL parsers, so the checked host could differ from the requested one.
        if ($url === '' || strlen($url) > self::MAX_URL_LENGTH || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new BlockedUrlException('malformed');
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new BlockedUrlException('malformed');
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new BlockedUrlException('scheme');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new BlockedUrlException('credentials');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, self::ALLOWED_PORTS, true)) {
            throw new BlockedUrlException('port');
        }

        [$host, $addresses] = $this->hostAddresses($parts['host']);

        foreach ($addresses as $address) {
            if (!$this->isPublicAddress($address)) {
                throw new BlockedUrlException('private_address');
            }
        }

        $normalized = $scheme . '://' . $host
            . (isset($parts['port']) ? ':' . $port : '')
            . ($parts['path'] ?? '/')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return new PublicUrl($normalized, $host, $port, $addresses);
    }

    public function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return !$this->inAnyRange($address, self::BLOCKED_IPV4);
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $this->inAnyRange($address, [self::PUBLIC_IPV6])
                && !$this->inAnyRange($address, self::BLOCKED_IPV6);
        }

        return false;
    }

    /**
     * @return array{0: string, 1: array<int, string>} host as it goes into the request, its addresses
     */
    private function hostAddresses(string $host): array
    {
        if (str_starts_with($host, '[')) {
            $address = trim($host, '[]');
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                throw new BlockedUrlException('host');
            }

            return [$host, [$address]];
        }

        // Internationalized names (for example .рф) are checked and requested in ASCII form.
        if (preg_match('/[^\x00-\x7f]/', $host)) {
            $ascii = function_exists('idn_to_ascii')
                ? idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46)
                : false;
            if ($ascii === false) {
                throw new BlockedUrlException('host');
            }
            $host = $ascii;
        }

        $host = rtrim(strtolower($host), '.');

        // A name without a dot is a local or container name ("localhost", "db", "web").
        if (!preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/', $host)) {
            throw new BlockedUrlException('host');
        }

        // A numeric last label means an IPv4 address: only the plain dotted form is
        // accepted, not the short, octal or hexadecimal ones.
        $labels = explode('.', $host);
        if (preg_match('/^(\d+|0x[0-9a-f]*)$/', end($labels))) {
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                throw new BlockedUrlException('host');
            }

            return [$host, [$host]];
        }

        $addresses = $this->resolve($host);
        if ($addresses === []) {
            throw new BlockedUrlException('unresolved');
        }

        return [$host, $addresses];
    }

    /**
     * @return array<int, string>
     */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return array_values(($this->resolver)($host));
        }

        $addresses = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (!empty($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * @param array<int, string> $ranges CIDR notation
     */
    private function inAnyRange(string $address, array $ranges): bool
    {
        $binary = inet_pton($address);

        foreach ($ranges as $range) {
            [$network, $bits] = explode('/', $range);
            $networkBinary = inet_pton($network);
            if (strlen($networkBinary) !== strlen($binary)) {
                continue;
            }

            $fullBytes = intdiv((int) $bits, 8);
            $remainder = (int) $bits % 8;
            if (strncmp($binary, $networkBinary, $fullBytes) !== 0) {
                continue;
            }
            if ($remainder === 0) {
                return true;
            }

            $mask = (0xff << (8 - $remainder)) & 0xff;
            if ((ord($binary[$fullBytes]) & $mask) === (ord($networkBinary[$fullBytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
