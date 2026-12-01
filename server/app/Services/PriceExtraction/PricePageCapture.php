<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs parser/capture_page.py: the screenshots and the visible text of a public web page.
 * The script decides which addresses the browser may reach; its answer is checked here.
 */
class PricePageCapture
{
    /** Codes of the script mapped to codes of a recognition. */
    private const ERRORS = [
        'url_not_allowed' => 'url_not_allowed',
        'blocked_by_site' => 'blocked_by_site',
        'page_status' => 'page_status',
        'timeout' => 'page_timeout',
        'unreachable' => 'page_unreachable',
        'empty_page' => 'empty_page',
    ];

    /**
     * @return array{final_url:string, title:string, captured_at:string, truncated:bool,
     *               screens:list<string>, lines:list<array{screen:int, cells:list<string>}>}
     *         screens are file paths inside $directory
     * @throws PriceExtractionException
     */
    public function capture(string $url, string $directory): array
    {
        $page = config('price_extraction.page');
        $process = new Process([
            (string) config('parser.python_path', 'python3'),
            base_path('parser/capture_page.py'),
            '--url', $url,
            '--output-dir', $directory,
            '--max-screens', (string) $page['max_screens'],
            '--max-lines', (string) $page['max_lines'],
            '--max-chars', (string) $page['max_chars'],
            '--timeout', (string) $page['timeout'],
        ], base_path(), $this->environment());
        $process->setTimeout((float) $page['process_timeout']);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw $this->failure('page_timeout');
        }

        return $this->read($process->getOutput(), $directory, $process->getErrorOutput());
    }

    /**
     * @return array<string, mixed> see capture()
     * @throws PriceExtractionException
     */
    public function read(string $output, string $directory, string $errorOutput = ''): array
    {
        $result = json_decode(trim($output), true);

        if (! is_array($result) || ($result['status'] ?? null) !== 'ok') {
            $code = is_array($result) ? (string) ($result['error'] ?? 'failed') : 'failed';
            Log::warning('price_extraction.page_capture_failed', [
                'error' => $code,
                'http_status' => $result['http_status'] ?? null,
                'detail' => mb_substr((string) ($result['detail'] ?? $errorOutput), 0, 1000),
            ]);

            throw $this->failure(self::ERRORS[$code] ?? 'capture_failed');
        }

        $page = config('price_extraction.page');
        $finalUrl = (string) ($result['final_url'] ?? '');
        $screens = $this->screens($result['screens'] ?? null, $directory, (int) $page['max_screens']);
        $lines = $this->lines($result['lines'] ?? null, count($screens), (int) $page['max_lines'], (int) $page['max_chars']);

        if (! preg_match('#^https?://#i', $finalUrl) || strlen($finalUrl) > 2048 || $screens === [] || $lines === []) {
            throw $this->failure('capture_failed');
        }

        return [
            'final_url' => $finalUrl,
            'title' => mb_substr(trim((string) ($result['title'] ?? '')), 0, 255),
            'captured_at' => (string) ($result['captured_at'] ?? ''),
            'truncated' => (bool) ($result['truncated'] ?? false),
            'screens' => $screens,
            'lines' => $lines,
        ];
    }

    /** @return list<string> */
    private function screens(mixed $names, string $directory, int $limit): array
    {
        if (! is_array($names) || count($names) > $limit) {
            return [];
        }

        $paths = [];
        foreach ($names as $name) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (! is_string($name) || ! preg_match('/^screen-\d+\.jpg$/', $name) || ! is_file($path) || filesize($path) === 0) {
                return [];
            }
            $paths[] = $path;
        }

        return $paths;
    }

    /** @return list<array{screen:int, cells:list<string>}> */
    private function lines(mixed $raw, int $screens, int $maxLines, int $maxChars): array
    {
        $lines = [];
        $characters = 0;
        foreach (is_array($raw) ? $raw : [] as $line) {
            $cells = [];
            foreach (is_array($line['cells'] ?? null) ? $line['cells'] : [] as $cell) {
                $cell = trim((string) preg_replace('/\s+/u', ' ', mb_scrub((string) $cell, 'UTF-8')));
                if ($cell !== '') {
                    $cells[] = mb_substr(str_replace('|', '/', $cell), 0, 1000);
                }
            }
            if ($cells === []) {
                continue;
            }
            $characters += mb_strlen(implode('', $cells));
            if (count($lines) >= $maxLines || $characters > $maxChars) {
                break;
            }
            $lines[] = ['screen' => max(1, min($screens, (int) ($line['screen'] ?? 1))), 'cells' => $cells];
        }

        return $lines;
    }

    /** The browser opens pages of strangers: it gets none of the application's settings. */
    private function environment(): array
    {
        $kept = ['PATH', 'HOME', 'LANG', 'TMPDIR'];
        $environment = [];
        foreach (array_keys(getenv() + $_ENV + $_SERVER) as $name) {
            if (! in_array($name, $kept, true)) {
                $environment[$name] = false;
            }
        }

        return [
            'PLAYWRIGHT_BROWSERS_PATH' => (string) config('price_extraction.page.browsers_path'),
            'PYTHONDONTWRITEBYTECODE' => '1',
        ] + $environment;
    }

    private function failure(string $code): PriceExtractionException
    {
        return new PriceExtractionException($code, PriceExtractionPresenter::message($code));
    }
}
