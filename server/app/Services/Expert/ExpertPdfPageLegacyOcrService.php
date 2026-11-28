<?php

declare(strict_types=1);

namespace App\Services\Expert;

use App\Jobs\Expert\RecognizeExpertPdfPageWithLegacyEngine;
use App\Models\Expert\ExpertMaterialPage;
use App\Models\Expert\ExpertProjectMaterial;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ExpertPdfPageLegacyOcrService
{
    private const ENGINE = 'tesseract-legacy';

    private const PENDING_TTL = 7200;

    public function __construct(
        private readonly ExpertPdfOcrCache $cache,
        private readonly ExpertPdfPageOcrService $ocr,
    ) {}

    /** @return array{status: string, text?: string}|null */
    public function status(ExpertProjectMaterial $material, ExpertMaterialPage $page): ?array
    {
        if (! $this->availableFor($material, $page)) {
            return null;
        }

        $version = $this->version();
        $key = $this->stateKey((int) $material->id, $page->page_number, $page->source_sha256, $version);
        $state = Cache::get($key);
        if (in_array($state['status'] ?? null, ['queued', 'running', 'failed'], true)) {
            return ['status' => $state['status']];
        }

        try {
            $cached = $this->cache->getPage($material, $page->page_number, $page->source_sha256, self::ENGINE, $version);
        } catch (ExpertStorageException) {
            return ['status' => 'failed'];
        }

        return $cached === null
            ? ['status' => 'idle']
            : ['status' => 'ready', 'text' => $cached['text']];
    }

    public function enqueue(ExpertProjectMaterial $material, ExpertMaterialPage $page): ?array
    {
        if (! $this->availableFor($material, $page)) {
            return null;
        }

        $version = $this->version();
        $key = $this->stateKey((int) $material->id, $page->page_number, $page->source_sha256, $version);
        Cache::lock($key.':enqueue', 15)->get(function () use ($key, $material, $page, $version): void {
            if (in_array($this->status($material, $page)['status'] ?? null, ['queued', 'running', 'ready'], true)) {
                return;
            }

            $token = (string) Str::uuid();
            Cache::put($key, ['status' => 'queued', 'token' => $token], self::PENDING_TTL);
            try {
                RecognizeExpertPdfPageWithLegacyEngine::dispatch(
                    (int) $material->id, $page->page_number, $page->source_sha256, $version, $token,
                );
            } catch (Throwable $exception) {
                $this->recordFailure($key, $token, (int) $material->id, $page->page_number, $exception);
            }
        });

        return $this->status($material, $page);
    }

    public function recognize(RecognizeExpertPdfPageWithLegacyEngine $job): void
    {
        $key = $this->stateKey($job->materialId, $job->pageNumber, $job->sourceSha256, $job->version);
        if (! $this->ownsState($key, $job->token)) {
            return;
        }
        Cache::put($key, ['status' => 'running', 'token' => $job->token], self::PENDING_TTL);

        $material = ExpertProjectMaterial::query()->with('project')->find($job->materialId);
        $samePage = $material?->pages()
            ->where('page_number', $job->pageNumber)->where('source_sha256', $job->sourceSha256)->exists();
        if (! $samePage || $this->modelDirectory() === '' || $this->version() !== $job->version) {
            Cache::forget($key);

            return;
        }

        $this->cache->rememberPage($material, $job->pageNumber, $job->sourceSha256, self::ENGINE, $job->version, function () use ($material, $job): array {
            $result = $this->ocr->recognizeWithLegacyEngine($material, $job->pageNumber, $job->sourceSha256, $this->modelDirectory());
            if (mb_strlen($result['text'], 'UTF-8') > max(1, (int) config('expert.material_page_processing.max_page_text_chars', 200000))) {
                throw new RuntimeException('Alternative OCR text exceeds the page limit.');
            }

            return $result;
        });

        if ($this->ownsState($key, $job->token)) {
            Cache::forget($key);
        }
    }

    public function markFailed(RecognizeExpertPdfPageWithLegacyEngine $job, Throwable $exception): void
    {
        $key = $this->stateKey($job->materialId, $job->pageNumber, $job->sourceSha256, $job->version);
        $this->recordFailure($key, $job->token, $job->materialId, $job->pageNumber, $exception);
    }

    private function availableFor(ExpertProjectMaterial $material, ExpertMaterialPage $page): bool
    {
        return $this->modelDirectory() !== ''
            && strtolower((string) $material->extension) === 'pdf'
            && is_string($page->source_sha256)
            && ctype_xdigit($page->source_sha256)
            && strlen($page->source_sha256) === 64;
    }

    private function ownsState(string $key, string $token): bool
    {
        return (Cache::get($key)['token'] ?? null) === $token;
    }

    private function recordFailure(string $key, string $token, int $materialId, int $pageNumber, Throwable $exception): void
    {
        if ($this->ownsState($key, $token)) {
            Cache::put($key, ['status' => 'failed', 'token' => $token], 600);
        }
        Log::warning('Expert legacy page OCR failed.', [
            'material_id' => $materialId,
            'page_number' => $pageNumber,
            'exception_class' => $exception::class,
        ]);
    }

    private function stateKey(int $materialId, int $page, string $sha256, string $version): string
    {
        return 'expert:legacy-page-ocr:'.hash('sha256', implode('|', [$materialId, $page, $sha256, $version]));
    }

    private function modelDirectory(): string
    {
        return trim((string) config('expert.material_page_ocr.legacy_model_directory', ''));
    }

    private function version(): string
    {
        return hash('sha256', implode('|', [
            'legacy-rus+eng-300dpi-v1',
            $this->modelDirectory(),
            (string) config('expert.material_page_ocr.legacy_version', 'v1'),
            (string) config('expert.material_page_render.version', 'v1'),
        ]));
    }
}
