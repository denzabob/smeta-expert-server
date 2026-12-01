<?php

namespace Tests\Unit\Services;

use App\Services\ScreenshotCaptureService;
use App\Support\Url\BlockedUrlException;
use App\Support\Url\PublicPageDownloader;
use App\Support\Url\PublicUrlGuard;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicPageDownloaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PublicUrlGuard::class, new PublicUrlGuard(fn () => ['93.184.216.34']));
        Http::preventStrayRequests();
    }

    public function test_redirects_are_followed_and_each_target_is_checked(): void
    {
        Http::fake([
            'https://shop.example.com/old' => Http::response('', 302, ['Location' => '/new']),
            'https://shop.example.com/new' => Http::response('page body'),
        ]);

        $response = $this->downloader()->get('https://shop.example.com/old');

        $this->assertSame('page body', $response->body());
        Http::assertSentCount(2);
    }

    public function test_redirect_to_an_internal_address_is_not_followed(): void
    {
        Http::fake([
            'https://shop.example.com/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/secret']),
        ]);

        $this->assertSame('private_address', $this->reason('https://shop.example.com/item'));
        Http::assertSentCount(1);
    }

    public function test_endless_redirects_are_stopped(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => '/again'])]);

        $this->assertSame('too_many_redirects', $this->reason('https://shop.example.com/again'));
        Http::assertSentCount(PublicPageDownloader::MAX_REDIRECTS + 1);
    }

    public function test_oversized_page_is_rejected(): void
    {
        Http::fake(['*' => Http::response(str_repeat('a', PublicPageDownloader::MAX_BYTES + 1))]);

        $this->assertSame('response_too_large', $this->reason('https://shop.example.com/huge'));
    }

    public function test_screenshot_of_an_internal_address_is_refused(): void
    {
        $result = app(ScreenshotCaptureService::class)->captureByUrl('http://127.0.0.1/admin', 1.0);

        $this->assertSame('error', $result['status']);
        $this->assertNull($result['screenshot_path']);
        $this->assertSame('url_not_allowed', $result['meta']['reason']);
    }

    private function downloader(): PublicPageDownloader
    {
        return app(PublicPageDownloader::class);
    }

    private function reason(string $url): ?string
    {
        try {
            $this->downloader()->get($url);
        } catch (BlockedUrlException $e) {
            return $e->reason;
        }

        return null;
    }
}
