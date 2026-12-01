<?php

namespace Tests\Unit\Services;

use App\Support\Url\BlockedUrlException;
use App\Support\Url\PublicUrlGuard;
use PHPUnit\Framework\TestCase;

class PublicUrlGuardTest extends TestCase
{
    public function test_forbidden_addresses_are_rejected(): void
    {
        $blocked = [
            'file://localhost/etc/passwd' => 'scheme',
            'ftp://example.com/file' => 'scheme',
            'gopher://example.com/' => 'scheme',
            'http://user:secret@example.com/' => 'credentials',
            'http://example.com:3306/' => 'port',
            'http://example.com:8080/' => 'port',
            'http://localhost/' => 'host',
            'http://db/' => 'host',
            'http://smeta_pma/' => 'host',
            'http://127.0.0.1/' => 'private_address',
            'http://0.0.0.0/' => 'private_address',
            'http://10.0.0.5/' => 'private_address',
            'http://172.18.0.2/' => 'private_address',
            'http://192.168.1.1/' => 'private_address',
            'http://100.64.0.1/' => 'private_address',
            'http://169.254.169.254/latest/meta-data' => 'private_address',
            'http://[::1]/' => 'private_address',
            'http://[::ffff:127.0.0.1]/' => 'private_address',
            'http://[fd00::1]/' => 'private_address',
            'http://[fe80::1]/' => 'private_address',
            'http://[2002:7f00:1::1]/' => 'private_address',
            'http://2130706433/' => 'host',
            'http://0x7f000001/' => 'host',
            'http://127.1/' => 'host',
            'http://0177.0.0.1/' => 'host',
            'http://example.com\\@127.0.0.1/' => 'malformed',
            'http://exa mple.com/' => 'malformed',
            '//example.com/page' => 'malformed',
        ];
        $guard = new PublicUrlGuard(fn () => ['93.184.216.34']);

        foreach ($blocked as $url => $reason) {
            $this->assertSame($reason, $this->reason($guard, $url), $url);
        }
    }

    public function test_host_name_is_judged_by_every_address_it_resolves_to(): void
    {
        $this->assertSame('private_address', $this->reason(new PublicUrlGuard(fn () => ['10.0.0.1']), 'https://intranet.example.com/'));
        $this->assertSame('private_address', $this->reason(new PublicUrlGuard(fn () => ['93.184.216.34', '127.0.0.1']), 'https://mixed.example.com/'));
        $this->assertSame('unresolved', $this->reason(new PublicUrlGuard(fn () => []), 'https://missing.example.com/'));
    }

    public function test_public_addresses_are_accepted_and_normalized(): void
    {
        $guard = new PublicUrlGuard(fn () => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']);

        $target = $guard->inspect('HTTPS://Shop.Example.COM./catalog/item?id=5#reviews');
        $this->assertSame('https://shop.example.com/catalog/item?id=5', $target->url);
        $this->assertSame('shop.example.com', $target->host);
        $this->assertSame(443, $target->port);
        $this->assertCount(2, $target->addresses);

        $this->assertSame(80, $guard->inspect('http://93.184.216.34/')->port);
        $this->assertSame('[2606:4700::1111]', $guard->inspect('https://[2606:4700::1111]/')->host);
    }

    public function test_cyrillic_domain_is_requested_in_ascii_form(): void
    {
        $target = (new PublicUrlGuard(fn () => ['93.184.216.34']))->inspect('https://мебель.рф/товар');

        $this->assertMatchesRegularExpression('/^xn--[a-z0-9-]+\.xn--p1ai$/', $target->host);
        $this->assertSame('https://' . $target->host . '/товар', $target->url);
    }

    private function reason(PublicUrlGuard $guard, string $url): ?string
    {
        try {
            $guard->inspect($url);
        } catch (BlockedUrlException $e) {
            return $e->reason;
        }

        return null;
    }
}
