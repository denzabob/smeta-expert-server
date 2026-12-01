<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use App\Models\PriceExtraction;
use App\Models\PriceExtractionPart;
use App\Models\PriceExtractionRow;
use App\Models\PriceExtractionSource;

/** API representation of a recognition request and its draft rows. */
class PriceExtractionPresenter
{
    private const ERRORS = [
        'not_configured' => 'Распознавание цен пока не настроено.',
        'ai_tokens_exceeded' => 'Недостаточно AI-токенов в этом месяце.',
        'ai_tokens_unavailable' => 'Не удалось проверить лимит AI-токенов.',
        'model_unsupported' => 'Выбранная модель не умеет читать такие файлы.',
        'timeout' => 'Модель не ответила вовремя. Повторите или уменьшите объём.',
        'provider_unavailable' => 'Сервис распознавания сейчас недоступен. Повторите позже.',
        'truncated' => 'Ответ модели не поместился целиком. Разделите прайс на меньшие части.',
        'invalid_response' => 'Модель вернула неразборчивый ответ. Повторите распознавание.',
        'unsupported_image' => 'Не удалось прочитать изображение.',
        'queue_unavailable' => 'Не удалось поставить задачу в очередь. Повторите позже.',
        'interrupted' => 'Распознавание прервалось. Повторите.',
        'internal' => 'Не удалось распознать эту часть.',
        // A web page as the source.
        'url_not_allowed' => 'Эту ссылку открыть нельзя. Нужна обычная ссылка на публичную страницу, начинающаяся с http или https.',
        'page_unreachable' => 'Не удалось открыть сайт. Проверьте ссылку или повторите позже.',
        'blocked_by_site' => 'Сайт не отдаёт страницу автоматически. Сделайте скриншот и загрузите его.',
        'page_status' => 'Страница не найдена или сайт ответил ошибкой. Проверьте ссылку.',
        'page_timeout' => 'Страница загружалась слишком долго. Повторите или загрузите скриншот.',
        'empty_page' => 'На странице не нашлось текста. Сделайте скриншот и загрузите его.',
        'capture_failed' => 'Не удалось сделать снимок страницы. Повторите позже или загрузите скриншот.',
        'storage_full' => 'В хранилище не хватает места для снимка страницы.',
    ];

    public static function message(string $code): string
    {
        return self::ERRORS[$code] ?? self::ERRORS['internal'];
    }

    /** A line of the list of recognitions; expects sources and rows_count / accepted_count. */
    public function summary(PriceExtraction $extraction): array
    {
        return [
            'id' => $extraction->id,
            'status' => $extraction->status,
            'source_kind' => $extraction->source_kind,
            // A captured page is listed by its address.
            'files' => $extraction->source_kind === PriceExtraction::KIND_URL
                ? [$extraction->final_url ?? $extraction->source_url]
                : $extraction->sources->pluck('original_filename')->all(),
            'rows_count' => (int) $extraction->rows_count,
            'accepted_count' => (int) $extraction->accepted_count,
            'price_import_id' => $extraction->price_import_id,
            'created_at' => $extraction->created_at?->toDateTimeString(),
        ];
    }

    public function present(PriceExtraction $extraction): array
    {
        $extraction->load(['sources', 'parts.rows', 'parts.tokenOperation']);
        $parts = $extraction->parts;
        $operations = $parts->map->tokenOperation->filter();

        $count = fn (string ...$statuses) => $parts->whereIn('status', $statuses)->count();

        return [
            'id' => $extraction->id,
            'status' => $extraction->status,
            'source_kind' => $extraction->source_kind,
            'sheet_name' => $extraction->sheet_name,
            'page' => $extraction->source_kind !== PriceExtraction::KIND_URL ? null : [
                'source_url' => $extraction->source_url,
                'final_url' => $extraction->final_url,
                'title' => $extraction->page_title,
                'captured_at' => $extraction->captured_at?->toDateTimeString(),
                'truncated' => (bool) $extraction->page_truncated,
            ],
            // Why a request failed before any model call; failures of parts are in "parts".
            'error_code' => $extraction->error_code,
            'error_message' => $extraction->error_code === null ? null : self::message($extraction->error_code),
            'created_at' => $extraction->created_at?->toDateTimeString(),
            'finished_at' => $extraction->finished_at?->toDateTimeString(),
            'price_import_id' => $extraction->price_import_id,
            'confirmed_at' => $extraction->confirmed_at?->toDateTimeString(),
            'progress' => [
                'total' => $parts->count(),
                'done' => $count(PriceExtractionPart::STATUS_DONE, PriceExtractionPart::STATUS_EMPTY),
                'failed' => $count(PriceExtractionPart::STATUS_FAILED),
            ],
            'tokens' => [
                'charged' => (int) $operations->sum('charged_tokens'),
            ],
            'sources' => $extraction->sources->map(fn (PriceExtractionSource $source) => [
                'id' => $source->id,
                'position' => $source->position,
                'name' => $source->original_filename,
                'mime_type' => $source->mime_type,
                'size' => $source->file_size,
                'url' => "/api/price-extractions/{$extraction->id}/sources/{$source->id}/file",
            ])->values()->all(),
            'parts' => $parts->map(fn (PriceExtractionPart $part) => [
                'position' => $part->position,
                'source_id' => $part->source_id,
                'status' => $part->status,
                'error_code' => $part->error_code,
                'error_message' => $part->error_code === null ? null : (self::ERRORS[$part->error_code] ?? self::ERRORS['internal']),
                'first_line' => $part->input_json['lines'][0]['line'] ?? null,
                'last_line' => $part->input_json === null ? null : (collect($part->input_json['lines'])->last()['line'] ?? null),
                'rows_count' => $part->rows->count(),
                'skipped_rows' => $part->skipped_rows,
            ])->values()->all(),
            'rows' => $parts->flatMap(fn (PriceExtractionPart $part) => $part->rows->map(fn (PriceExtractionRow $row) => [
                'id' => $row->id,
                'part' => $part->position,
                'source_id' => $row->source_id,
                'name' => $row->name,
                'price' => (float) $row->price,
                'price_text' => $row->price_text,
                'unit' => $row->unit,
                'note' => $row->note,
                'source_line' => $row->source_line,
                'source_excerpt' => $row->source_excerpt,
                'verification' => $row->verification,
                // name, price and unit above are what was recognized; "final" is what will be imported.
                'decision' => $row->decision,
                'final' => ['name' => $row->finalName(), 'price' => $row->finalPrice(), 'unit' => $row->finalUnit()],
                'needs_confirmation' => $row->needsConfirmation(),
                'confirmed_unverified' => $row->confirmed_unverified,
                'correction_note' => $row->correctionNote(),
                'price_import_item_id' => $row->price_import_item_id,
            ]))->values()->all(),
        ];
    }
}
