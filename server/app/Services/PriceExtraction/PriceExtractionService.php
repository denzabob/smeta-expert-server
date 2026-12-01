<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use App\Jobs\ProcessPriceExtractionPart;
use App\Models\PriceExtraction;
use App\Models\PriceExtractionPart;
use App\Models\PriceExtractionSource;
use App\Models\User;
use App\Services\Billing\AiTokens\AiTokenMeter;
use App\Services\LLM\LLMSettingsRepository;
use App\Services\LLM\LLMTaskProfileResolver;
use App\Services\Storage\AccountFileStorage;
use App\Services\Storage\ObjectStorage;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Starts AI price recognition of one table file or up to a few screenshots, and keeps the
 * status of a request in step with its parts. Nothing is written to the price base here.
 */
class PriceExtractionService
{
    public const TABLE_EXTENSIONS = ['xlsx', 'xls', 'ods', 'csv', 'txt'];
    public const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp'];

    public function __construct(
        private readonly LLMTaskProfileResolver $profiles,
        private readonly LLMSettingsRepository $settings,
        private readonly AiTokenMeter $meter,
        private readonly AccountFileStorage $accountFiles,
        private readonly PriceTableSource $tables,
        private readonly PriceScreenshotPreparer $screenshots,
        private readonly PriceExtractionPrompt $prompt,
        private readonly Dispatcher $bus,
    ) {}

    /** The enabled model profile, provided its provider has a key. */
    public function profile(): array
    {
        $profile = $this->profiles->active(LLMTaskProfileResolver::PRICE_EXTRACTION);

        if ($profile === null || empty($this->settings->getProviderSettings($profile['provider'])['api_key'])) {
            throw new PriceExtractionException('not_configured', 'Распознавание цен пока не настроено.', 503);
        }

        return $profile;
    }

    /** Upper limit of the answer to one part; also what a reservation allows for it. */
    public function maxOutputTokens(array $profile): int
    {
        $configured = (int) ($profile['max_output_tokens'] ?? 0);

        return $configured > 0 ? $configured : (int) config('price_extraction.default_max_output_tokens');
    }

    /**
     * @param list<UploadedFile> $files
     * @throws PriceExtractionException
     */
    public function create(User $user, array $files, int $sheetIndex = 0): PriceExtraction
    {
        $profile = $this->profile();
        $kind = $this->kind($files);
        $sheetName = null;

        // One entry per model call: which file it reads and what it sends.
        $parts = [];
        if ($kind === PriceExtraction::KIND_TABLE) {
            $table = $this->tables->read($files[0], $sheetIndex);
            $sheetName = $table['sheet_name'];
            foreach ($table['parts'] as $input) {
                $parts[] = ['source' => 0, 'input' => $input, 'input_tokens' => $this->prompt->estimateTableTokens($input)];
            }
        } else {
            foreach ($files as $index => $file) {
                $this->screenshots->inspect($file->getRealPath(), $file->getClientOriginalName());
                $parts[] = ['source' => $index, 'input' => null, 'input_tokens' => $this->prompt->estimateImageTokens()];
            }
        }

        $this->assertTokensAvailable($user, $parts, $this->maxOutputTokens($profile));

        $uploads = $this->accountFiles->prepareUploads('price-extractions/' . Str::uuid(), $files, (int) $user->id);

        $extraction = $this->accountFiles->commit($uploads, function () use ($user, $files, $uploads, $kind, $sheetName, $parts) {
            $extraction = PriceExtraction::create([
                'user_id' => $user->id,
                'source_kind' => $kind,
                'status' => PriceExtraction::STATUS_QUEUED,
                'sheet_name' => $sheetName === null ? null : mb_substr($sheetName, 0, 255),
            ]);

            $sources = [];
            foreach ($files as $index => $file) {
                $sources[$index] = PriceExtractionSource::create([
                    'extraction_id' => $extraction->id,
                    'user_id' => $user->id,
                    'position' => $index + 1,
                    'file_path' => $uploads[$index]->path(),
                    'storage_disk' => ObjectStorage::DISK,
                    'original_filename' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'mime_type' => mb_substr((string) ($file->getMimeType() ?: 'application/octet-stream'), 0, 127),
                    'file_size' => (int) $file->getSize(),
                    'sha256' => hash_file('sha256', $file->getRealPath()),
                ]);
            }

            foreach ($parts as $index => $part) {
                PriceExtractionPart::create([
                    'extraction_id' => $extraction->id,
                    'source_id' => $sources[$part['source']]->id,
                    'position' => $index + 1,
                    'status' => PriceExtractionPart::STATUS_PENDING,
                    'input_json' => $part['input'],
                    'estimated_input_tokens' => $part['input_tokens'],
                ]);
            }

            return $extraction;
        });

        $this->dispatchParts($extraction);

        return $extraction->fresh();
    }

    /** Recompute the status from the parts. */
    public function refreshStatus(int $extractionId): void
    {
        DB::transaction(function () use ($extractionId) {
            $extraction = PriceExtraction::query()->whereKey($extractionId)->lockForUpdate()->first();
            if ($extraction === null) {
                return;
            }

            // Read after the lock, so parts finished by other workers are visible. The parts
            // are not locked: a worker saving rows holds its part and needs this row.
            $statuses = $extraction->parts()->pluck('status');
            // A page still being captured, or one whose capture failed, has no parts yet.
            if ($statuses->isEmpty()) {
                return;
            }
            $pending = $statuses->filter(fn ($s) => $s === PriceExtractionPart::STATUS_PENDING)->count();
            $running = $statuses->contains(PriceExtractionPart::STATUS_PROCESSING);

            if ($running || $pending > 0) {
                $extraction->update([
                    'status' => ! $running && $pending === $statuses->count()
                        ? PriceExtraction::STATUS_QUEUED
                        : PriceExtraction::STATUS_PROCESSING,
                    'finished_at' => null,
                ]);

                return;
            }

            $failed = $statuses->contains(PriceExtractionPart::STATUS_FAILED);
            $extraction->update([
                'status' => match (true) {
                    ! $failed => PriceExtraction::STATUS_COMPLETED,
                    $statuses->contains(PriceExtractionPart::STATUS_DONE) => PriceExtraction::STATUS_PARTIAL,
                    default => PriceExtraction::STATUS_FAILED,
                },
                'finished_at' => $extraction->finished_at ?? now(),
            ]);
        }, 3);
    }

    public function dispatchParts(PriceExtraction $extraction): void
    {
        foreach ($extraction->parts()->get() as $part) {
            try {
                $this->bus->dispatch((new ProcessPriceExtractionPart((int) $part->id))
                    ->onConnection((string) config('price_extraction.queue_connection')));
            } catch (\Throwable $exception) {
                report($exception);
                app(PriceExtractionProcessor::class)->abandon((int) $part->id, 'queue_unavailable');
            }
        }
    }

    /** @param list<UploadedFile> $files */
    private function kind(array $files): string
    {
        $extensions = array_map(fn (UploadedFile $file) => strtolower($file->getClientOriginalExtension()), $files);

        if ($files !== [] && array_diff($extensions, self::IMAGE_EXTENSIONS) === []) {
            $max = (int) config('price_extraction.max_images');
            if (count($files) > $max) {
                throw new PriceExtractionException('too_many_files', "Можно загрузить не более {$max} скриншотов за раз.");
            }

            return PriceExtraction::KIND_IMAGES;
        }

        if (count($files) === 1 && in_array($extensions[0], self::TABLE_EXTENSIONS, true)) {
            return PriceExtraction::KIND_TABLE;
        }

        throw new PriceExtractionException(
            'unsupported_files',
            'Загрузите один файл таблицы (xlsx, xls, ods, csv, txt) или скриншоты (png, jpg, webp).',
        );
    }

    /**
     * Nothing starts unless the whole request fits into the remaining limit.
     *
     * @param list<array{input_tokens:int}> $parts
     * @throws PriceExtractionException
     */
    public function assertTokensAvailable(User $user, array $parts, int $maxOutputTokens): void
    {
        $required = array_sum(array_column($parts, 'input_tokens')) + count($parts) * $maxOutputTokens;
        $balance = $this->meter->balance((int) $user->id);

        if (! $balance->isUnlimited() && $required > $balance->available()) {
            throw new PriceExtractionException(
                'ai_tokens_exceeded',
                'Недостаточно AI-токенов в этом месяце для этого прайса.',
                402,
                ['required' => $required, 'balance' => $balance->toArray()],
            );
        }
    }
}
