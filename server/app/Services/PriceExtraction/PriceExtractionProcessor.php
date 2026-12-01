<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use App\Models\AiTokenOperation;
use App\Models\PriceExtraction;
use App\Models\PriceExtractionPart;
use App\Models\PriceExtractionRow;
use App\Services\Billing\AiTokens\AiTokenLimitExceededException;
use App\Services\Billing\AiTokens\AiTokenLimitUnavailableException;
use App\Services\Billing\AiTokens\AiTokenMeter;
use App\Services\LLM\DTO\LLMChatRequest;
use App\Services\LLM\DTO\LLMChatResponse;
use App\Services\LLM\Exceptions\LLMChatUnavailableException;
use App\Services\LLM\Exceptions\LLMUnsupportedCapabilityException;
use App\Services\LLM\LLMRouter;
use App\Services\LLM\LLMTaskProfileResolver;
use App\Services\Storage\ObjectStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Processes one part: reserve tokens, call the model, check and store the rows, charge.
 * Only a part that produced rows is charged; every other outcome releases the tokens.
 */
class PriceExtractionProcessor
{
    public const FEATURE = 'price_extraction';

    public function __construct(
        private readonly PriceExtractionService $extractions,
        private readonly AiTokenMeter $meter,
        private readonly LLMRouter $router,
        private readonly PriceExtractionPrompt $prompt,
        private readonly PriceExtractionResponseParser $parser,
        private readonly PriceExtractionVerifier $verifier,
        private readonly PriceScreenshotPreparer $screenshots,
        private readonly ObjectStorage $objects,
    ) {}

    /** Safe to repeat: only a pending part is taken. */
    public function process(int $partId): void
    {
        $claimed = PriceExtractionPart::query()
            ->whereKey($partId)
            ->where('status', PriceExtractionPart::STATUS_PENDING)
            ->update(['status' => PriceExtractionPart::STATUS_PROCESSING, 'started_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $part = PriceExtractionPart::query()->with(['extraction', 'source'])->findOrFail($partId);
        $this->extractions->refreshStatus((int) $part->extraction_id);

        $operation = null;
        $response = null;
        try {
            $profile = $this->extractions->profile();
            $maxOutput = $this->extractions->maxOutputTokens($profile);

            $operation = $this->meter->reserve(
                (int) $part->extraction->user_id,
                self::FEATURE,
                $part->estimated_input_tokens + $maxOutput,
                "price_extraction:{$part->extraction_id}:{$part->id}",
            );
            $part->update(['ai_token_operation_id' => $operation->id]);

            $response = $this->router->chat(
                $this->request($part, $maxOutput),
                correlationId: (string) Str::uuid(),
                taskProfile: LLMTaskProfileResolver::PRICE_EXTRACTION,
            );

            if ($response->isTruncated()) {
                throw new PriceExtractionException('truncated', 'Ответ модели обрезан.');
            }

            $parsed = $this->parser->parse($response->content);
            if ($parsed['rows'] === []) {
                $this->finishWithoutRows($part, PriceExtractionPart::STATUS_EMPTY, null, $operation, $response);
            } else {
                $this->store($part, $parsed, $operation, $response);
            }
        } catch (Throwable $exception) {
            $this->finishWithoutRows(
                $part,
                PriceExtractionPart::STATUS_FAILED,
                $this->errorCode($exception, $part),
                $operation,
                $response,
            );
        }

        $this->extractions->refreshStatus((int) $part->extraction_id);
    }

    /** Close a part whose job is gone (timeout, crash, queue failure) and free its tokens. */
    public function abandon(int $partId, string $errorCode = 'interrupted'): void
    {
        $part = DB::transaction(function () use ($partId, $errorCode) {
            $part = PriceExtractionPart::query()->whereKey($partId)->lockForUpdate()->first();
            if ($part === null || ! in_array($part->status, [PriceExtractionPart::STATUS_PENDING, PriceExtractionPart::STATUS_PROCESSING], true)) {
                return null;
            }
            if ($part->ai_token_operation_id !== null) {
                $this->meter->release((int) $part->ai_token_operation_id, $errorCode);
            }
            $part->update(['status' => PriceExtractionPart::STATUS_FAILED, 'error_code' => $errorCode, 'finished_at' => now()]);

            return $part;
        }, 3);

        if ($part !== null) {
            $this->extractions->refreshStatus((int) $part->extraction_id);
        }
    }

    /** Parts stuck in processing have lost their worker. */
    public function expireStale(PriceExtraction $extraction): void
    {
        $extraction->parts()
            ->where('status', PriceExtractionPart::STATUS_PROCESSING)
            ->where('started_at', '<', now()->subMinutes((int) config('price_extraction.stale_after_minutes')))
            ->pluck('id')
            ->each(fn ($id) => $this->abandon((int) $id));
    }

    private function request(PriceExtractionPart $part, int $maxOutput): LLMChatRequest
    {
        // The model profile overrides the first two when the administrator set them.
        $parameters = [
            'max_tokens' => $maxOutput,
            'temperature' => 0.0,
            'timeout' => (int) config('price_extraction.request_timeout'),
        ];

        // A table and the text of a web page go to the model as numbered lines.
        if ($part->input_json !== null) {
            return $this->prompt->tableRequest($part->input_json, $parameters);
        }

        $source = $part->source;
        $image = $this->objects->withTemporaryFile(
            $source->storage_disk,
            $source->file_path,
            pathinfo($source->file_path, PATHINFO_EXTENSION),
            fn (string $path) => $this->screenshots->prepare($path, $source->original_filename, 'price-extraction-source-' . $source->id),
        );

        return $this->prompt->imageRequest($image, $part->position, $part->extraction->parts()->count(), $parameters);
    }

    private function store(PriceExtractionPart $part, array $parsed, AiTokenOperation $operation, LLMChatResponse $response): void
    {
        $rows = $this->verifier->verify($parsed['rows'], $part->input_json);
        // On a web page a row points to the screenshot that shows its line.
        $screenSources = $part->input_json['screen_sources'] ?? [];
        $lineScreens = array_column($part->input_json['lines'] ?? [], 'screen', 'line');

        // A provider that reports no usage must not make the call free.
        $promptTokens = $response->promptTokens ?? $part->estimated_input_tokens;
        $completionTokens = $response->completionTokens ?? $this->prompt->estimateText($response->content);

        $stored = DB::transaction(function () use ($part, $parsed, $rows, $operation, $response, $promptTokens, $completionTokens, $screenSources, $lineScreens) {
            $current = PriceExtractionPart::query()->whereKey($part->id)->lockForUpdate()->first();
            if ($current?->status !== PriceExtractionPart::STATUS_PROCESSING) {
                return false;
            }

            foreach ($rows as $index => $row) {
                PriceExtractionRow::create([
                    'extraction_id' => $part->extraction_id,
                    'part_id' => $part->id,
                    'source_id' => $screenSources[$lineScreens[$row['source_line'] ?? 0] ?? 0] ?? $part->source_id,
                    'position' => $index + 1,
                    'name' => $row['name'],
                    'price' => $row['price'],
                    'price_text' => $row['price_text'],
                    'unit' => $row['unit'],
                    'note' => $row['note'],
                    'source_line' => $row['source_line'],
                    'source_excerpt' => $row['source_excerpt'],
                    'verification' => $row['verification'],
                ]);
            }

            $this->meter->charge($operation->id, $promptTokens, $completionTokens, $response->provider, $response->model);
            $current->update([
                'status' => PriceExtractionPart::STATUS_DONE,
                'skipped_rows' => $parsed['skipped'],
                'provider' => $response->provider,
                'model' => $response->model,
                'finished_at' => now(),
            ]);

            return true;
        }, 3);

        if (! $stored) {
            $this->meter->release($operation->id, 'interrupted', $promptTokens, $completionTokens, $response->provider, $response->model);
        }
    }

    private function finishWithoutRows(
        PriceExtractionPart $part,
        string $status,
        ?string $errorCode,
        ?AiTokenOperation $operation,
        ?LLMChatResponse $response,
    ): void {
        try {
            if ($operation !== null) {
                $this->meter->release(
                    $operation->id,
                    $errorCode ?? 'nothing_recognized',
                    $response?->promptTokens,
                    $response?->completionTokens,
                    $response?->provider,
                    $response?->model,
                );
            }
        } catch (Throwable $exception) {
            // The reservation expires by itself; the part must still be closed.
            report($exception);
        }

        PriceExtractionPart::query()
            ->whereKey($part->id)
            ->where('status', PriceExtractionPart::STATUS_PROCESSING)
            ->update([
                'status' => $status,
                'error_code' => $errorCode,
                'provider' => $response?->provider,
                'model' => $response?->model,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function errorCode(Throwable $exception, PriceExtractionPart $part): string
    {
        $code = match (true) {
            $exception instanceof PriceExtractionException => $exception->errorCode,
            $exception instanceof AiTokenLimitExceededException => 'ai_tokens_exceeded',
            $exception instanceof AiTokenLimitUnavailableException => 'ai_tokens_unavailable',
            $exception instanceof LLMUnsupportedCapabilityException => 'model_unsupported',
            $exception instanceof LLMChatUnavailableException => $exception->isTimeout() ? 'timeout' : 'provider_unavailable',
            default => 'internal',
        };

        // Expected failures log only identifiers and the error class: their messages may
        // quote client data. Unexpected ones are also reported in full.
        Log::warning('Price extraction part failed.', [
            'extraction_id' => $part->extraction_id,
            'part_id' => $part->id,
            'error_code' => $code,
            'exception_class' => $exception::class,
        ]);
        if ($code === 'internal') {
            report($exception);
        }

        return $code;
    }
}
