<?php

namespace App\Support\Url;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * GET for a user-supplied URL: every address, including each redirect target, passes
 * PublicUrlGuard, the connection goes to the checked IP addresses, and redirects,
 * time and body size are limited.
 */
class PublicPageDownloader
{
    public const MAX_REDIRECTS = 5;

    public const MAX_BYTES = 5 * 1024 * 1024;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const TIMEOUT_SECONDS = 12;

    public function __construct(private readonly PublicUrlGuard $guard) {}

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $options extra Guzzle options; the safety options cannot be overridden
     *
     * @throws BlockedUrlException when the address, a redirect or the response size is not allowed
     */
    public function get(string $url, array $headers = [], array $options = [], bool $verifyTls = true): Response
    {
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $target = $this->guard->inspect($url);
            $response = $this->request($target, $headers, $options, $verifyTls);

            $location = $response->redirect() ? (string) $response->header('Location') : '';
            if ($location === '') {
                return $response;
            }

            $url = (string) UriResolver::resolve(new Uri($target->url), new Uri($location));
        }

        throw new BlockedUrlException('too_many_redirects');
    }

    private function request(PublicUrl $target, array $headers, array $options, bool $verifyTls): Response
    {
        if (!in_array(SizeLimitFilter::NAME, stream_get_filters(), true)) {
            stream_filter_register(SizeLimitFilter::NAME, SizeLimitFilter::class);
        }

        $size = (object) ['limit' => self::MAX_BYTES, 'written' => 0, 'exceeded' => false];
        $body = fopen('php://temp', 'w+');
        stream_filter_append($body, SizeLimitFilter::NAME, STREAM_FILTER_WRITE, $size);

        $curl = $options['curl'] ?? [];
        if (!filter_var(trim($target->host, '[]'), FILTER_VALIDATE_IP)) {
            $addresses = array_map(
                fn (string $address) => str_contains($address, ':') ? '[' . $address . ']' : $address,
                $target->addresses,
            );
            // Connect to the addresses that were checked, whatever DNS answers now.
            $curl[CURLOPT_RESOLVE] = [$target->host . ':' . $target->port . ':' . implode(',', $addresses)];
        }

        $request = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::TIMEOUT_SECONDS)
            ->withHeaders($headers)
            ->withOptions(array_merge($options, [
                'allow_redirects' => false,
                // A proxy from the environment would resolve the name itself.
                'proxy' => '',
                'sink' => $body,
                'curl' => $curl,
            ]));

        if (!$verifyTls) {
            $request = $request->withoutVerifying();
        }

        try {
            $response = $request->get($target->url);
        } catch (\Throwable $exception) {
            if ($size->exceeded) {
                throw new BlockedUrlException('response_too_large', $exception);
            }
            throw $exception;
        }

        if ($size->exceeded) {
            throw new BlockedUrlException('response_too_large');
        }

        return $response;
    }
}
