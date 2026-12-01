<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use App\Jobs\CapturePriceExtractionPage;
use App\Models\PriceExtraction;
use App\Models\PriceExtractionPart;
use App\Models\PriceExtractionSource;
use App\Models\User;
use App\Services\Billing\AiTokens\AiTokenLimitUnavailableException;
use App\Services\Storage\AccountFileStorage;
use App\Services\Storage\ObjectStorage;
use App\Services\Storage\StorageQuotaException;
use App\Support\Url\BlockedUrlException;
use App\Support\Url\PublicUrlGuard;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * Recognition of a web page: the page is captured in the queue, its screenshots and text are
 * stored as the sources, and only then the text goes to the model.
 */
class PriceExtractionPageService
{
    public function __construct(
        private readonly PriceExtractionService $extractions,
        private readonly PricePageCapture $pages,
        private readonly PriceExtractionPrompt $prompt,
        private readonly AccountFileStorage $accountFiles,
        private readonly PublicUrlGuard $guard,
        private readonly Dispatcher $bus,
    ) {}

    /** @throws PriceExtractionException */
    public function start(User $user, string $url): PriceExtraction
    {
        $profile = $this->extractions->profile();
        $url = $this->checkedUrl($url);
        // The page is not opened for someone who cannot pay for even a small answer.
        $this->extractions->assertTokensAvailable(
            $user,
            [['input_tokens' => $this->prompt->estimateText('')]],
            $this->extractions->maxOutputTokens($profile),
        );

        $extraction = DB::transaction(function () use ($user, $url) {
            // The lock keeps two quick requests from passing the limit together.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $active = PriceExtraction::query()
                ->where('user_id', $user->id)
                ->where('source_kind', PriceExtraction::KIND_URL)
                ->whereIn('status', [PriceExtraction::STATUS_QUEUED, PriceExtraction::STATUS_PROCESSING])
                ->whereDoesntHave('parts')
                ->count();
            if ($active >= (int) config('price_extraction.page.max_active_per_user')) {
                throw new PriceExtractionException(
                    'too_many_pages',
                    'Предыдущие страницы ещё снимаются. Дождитесь окончания.',
                    429,
                );
            }

            return PriceExtraction::create([
                'user_id' => $user->id,
                'source_kind' => PriceExtraction::KIND_URL,
                'status' => PriceExtraction::STATUS_QUEUED,
                'source_url' => $url,
            ]);
        }, 3);

        try {
            $this->bus->dispatch((new CapturePriceExtractionPage((int) $extraction->id))
                ->onConnection((string) config('price_extraction.queue_connection')));
        } catch (Throwable $exception) {
            report($exception);
            $this->fail((int) $extraction->id, 'queue_unavailable');
        }

        return $extraction->fresh();
    }

    /** Safe to repeat: only a waiting page is taken. */
    public function capture(int $extractionId): void
    {
        $claimed = PriceExtraction::query()
            ->whereKey($extractionId)
            ->where('source_kind', PriceExtraction::KIND_URL)
            ->where('status', PriceExtraction::STATUS_QUEUED)
            ->update(['status' => PriceExtraction::STATUS_PROCESSING, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $extraction = PriceExtraction::query()->findOrFail($extractionId);
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'price-page-' . bin2hex(random_bytes(16));

        try {
            File::makeDirectory($directory, 0700);
            $this->store($extraction, $this->pages->capture((string) $extraction->source_url, $directory), $directory);
        } catch (PriceExtractionException $exception) {
            $this->fail($extractionId, $exception->errorCode);
        } catch (StorageQuotaException) {
            $this->fail($extractionId, 'storage_full');
        } catch (Throwable $exception) {
            report($exception);
            $this->fail($extractionId, 'capture_failed');
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /** Close a capture that gave no parts: it failed, or its job is gone. */
    public function fail(int $extractionId, string $errorCode = 'interrupted'): void
    {
        PriceExtraction::query()
            ->whereKey($extractionId)
            ->where('source_kind', PriceExtraction::KIND_URL)
            ->whereIn('status', [PriceExtraction::STATUS_QUEUED, PriceExtraction::STATUS_PROCESSING])
            ->whereDoesntHave('parts')
            ->update([
                'status' => PriceExtraction::STATUS_FAILED,
                'error_code' => $errorCode,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /** A capture still running long after it was taken has lost its worker. */
    public function expireStale(PriceExtraction $extraction): void
    {
        if ($extraction->source_kind === PriceExtraction::KIND_URL
            && $extraction->status === PriceExtraction::STATUS_PROCESSING
            && $extraction->updated_at?->lt(now()->subMinutes((int) config('price_extraction.stale_after_minutes')))) {
            $this->fail((int) $extraction->id);
        }
    }

    private function checkedUrl(string $url): string
    {
        $url = trim($url);
        if ($url !== '' && ! preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            $url = 'https://' . $url;
        }

        try {
            return $this->guard->inspect($url)->url;
        } catch (BlockedUrlException $exception) {
            $code = $exception->reason === 'unresolved' ? 'page_unreachable' : 'url_not_allowed';

            throw new PriceExtractionException($code, PriceExtractionPresenter::message($code));
        }
    }

    /** @param array<string, mixed> $page */
    private function store(PriceExtraction $extraction, array $page, string $directory): void
    {
        $textPath = $directory . DIRECTORY_SEPARATOR . 'page-text.txt';
        File::put($textPath, $this->text($page));

        $files = [];
        foreach ($page['screens'] as $index => $path) {
            $files[] = ['path' => $path, 'name' => 'Снимок страницы, экран ' . ($index + 1) . '.jpg', 'mime' => 'image/jpeg'];
        }
        $files[] = ['path' => $textPath, 'name' => 'Текст страницы.txt', 'mime' => 'text/plain'];

        $uploads = [];
        $collection = 'price-extractions/' . Str::uuid();
        try {
            foreach ($files as $index => $file) {
                $files[$index] += ['size' => (int) filesize($file['path']), 'sha256' => hash_file('sha256', $file['path'])];
                $uploads[] = $this->accountFiles->prepareFile($collection, $file['path'], (int) $extraction->user_id);
            }
        } catch (Throwable $exception) {
            $this->accountFiles->discard($uploads);
            throw $exception;
        }

        $parts = $this->parts($page['lines']);
        // Why the model cannot be called, if it cannot: the snapshot is stored anyway.
        $problem = $this->obstacle($extraction, $parts);

        $stored = $this->accountFiles->commit($uploads, function () use ($extraction, $page, $files, $uploads, $parts, $problem) {
            $current = PriceExtraction::query()->whereKey($extraction->id)->lockForUpdate()->first();
            // Deleted or given up while the page was being captured: nothing is kept.
            if ($current === null || $current->status !== PriceExtraction::STATUS_PROCESSING) {
                return null;
            }

            $sources = [];
            foreach ($files as $index => $file) {
                $sources[$index] = PriceExtractionSource::create([
                    'extraction_id' => $current->id,
                    'user_id' => $current->user_id,
                    'position' => $index + 1,
                    'file_path' => $uploads[$index]->path(),
                    'storage_disk' => ObjectStorage::DISK,
                    'original_filename' => $file['name'],
                    'mime_type' => $file['mime'],
                    'file_size' => $file['size'],
                    'sha256' => $file['sha256'],
                ]);
            }
            $current->update([
                'final_url' => $page['final_url'],
                'page_title' => $page['title'] ?: null,
                'captured_at' => $this->capturedAt($page['captured_at']),
                'page_truncated' => $page['truncated'],
            ]);

            if ($problem !== null) {
                $current->update([
                    'status' => PriceExtraction::STATUS_FAILED,
                    'error_code' => $problem,
                    'finished_at' => now(),
                ]);

                return null;
            }

            $screenSources = [];
            foreach (array_keys($page['screens']) as $index) {
                $screenSources[$index + 1] = (int) $sources[$index]->id;
            }
            foreach ($parts as $index => $part) {
                PriceExtractionPart::create([
                    'extraction_id' => $current->id,
                    'source_id' => $screenSources[$part['input']['lines'][0]['screen']],
                    'position' => $index + 1,
                    'status' => PriceExtractionPart::STATUS_PENDING,
                    'input_json' => $part['input'] + ['screen_sources' => $screenSources],
                    'estimated_input_tokens' => $part['input_tokens'],
                ]);
            }

            return $current;
        });

        if ($stored !== null) {
            $this->extractions->dispatchParts($stored);
        }
    }

    /** @param list<array{input_tokens:int}> $parts */
    private function obstacle(PriceExtraction $extraction, array $parts): ?string
    {
        try {
            $profile = $this->extractions->profile();
            $this->extractions->assertTokensAvailable(
                $extraction->user()->firstOrFail(),
                $parts,
                $this->extractions->maxOutputTokens($profile),
            );
        } catch (PriceExtractionException $exception) {
            return $exception->errorCode;
        } catch (AiTokenLimitUnavailableException) {
            return 'ai_tokens_unavailable';
        }

        return null;
    }

    /**
     * Blocks of numbered lines, small enough for one model call each.
     *
     * @param list<array{screen:int, cells:list<string>}> $lines
     * @return list<array{input: array, input_tokens: int}>
     */
    private function parts(array $lines): array
    {
        $numbered = [];
        foreach ($lines as $index => $line) {
            $numbered[] = ['line' => $index + 1, 'cells' => $line['cells'], 'screen' => $line['screen']];
        }

        $parts = [];
        foreach (array_chunk($numbered, max(1, (int) config('price_extraction.rows_per_part'))) as $number => $chunk) {
            // Later blocks repeat the top of the page, where its headings usually are.
            $input = ['kind' => 'page', 'context' => $number === 0 ? [] : array_slice($numbered, 0, 5), 'lines' => $chunk];
            $parts[] = ['input' => $input, 'input_tokens' => $this->prompt->estimateTableTokens($input)];
        }

        return $parts;
    }

    /** @param array<string, mixed> $page */
    private function text(array $page): string
    {
        $text = "Адрес: {$page['final_url']}\nСнято: {$page['captured_at']}\nЗаголовок: {$page['title']}\n"
            . ($page['truncated'] ? "Страница снята не полностью.\n" : '');

        $screen = 0;
        foreach ($page['lines'] as $index => $line) {
            if ($line['screen'] !== $screen) {
                $screen = $line['screen'];
                $text .= "\n--- Экран {$screen} ---\n";
            }
            $text .= ($index + 1) . ' | ' . implode(' | ', $line['cells']) . "\n";
        }

        return $text;
    }

    private function capturedAt(string $value): Carbon
    {
        try {
            return $value === '' ? now() : Carbon::parse($value)->setTimezone((string) config('app.timezone'));
        } catch (Throwable) {
            return now();
        }
    }
}
