<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use App\Models\PriceExtraction;
use App\Models\PriceExtractionPart;
use App\Models\PriceExtractionRow;
use App\Models\PriceImport;
use App\Models\User;
use App\Services\PriceImportService;
use Illuminate\Support\Facades\DB;

/**
 * The user's review of a recognition: accept, correct or reject rows, then turn the
 * accepted ones into an ordinary price import. Nothing becomes a price without this.
 */
class PriceExtractionReviewService
{
    // price_import_items.value is decimal(12,2).
    private const MAX_IMPORT_PRICE = 9_999_999_999.99;

    public function __construct(private readonly PriceImportService $imports) {}

    /**
     * @param list<array{id:int, decision:string, name?:?string, price?:mixed, unit?:?string, confirm_unverified?:bool}> $changes
     *        a value that is absent or null keeps what is there
     * @throws PriceExtractionException
     */
    public function decide(PriceExtraction $extraction, array $changes): void
    {
        DB::transaction(function () use ($extraction, $changes) {
            $this->lockOpenDraft((int) $extraction->id);

            $ids = array_column($changes, 'id');
            $rows = PriceExtractionRow::query()
                ->where('extraction_id', $extraction->id)
                ->whereIn('id', $ids)
                ->get()
                ->keyBy('id');
            if ($rows->count() !== count(array_unique($ids))) {
                throw new PriceExtractionException('unknown_row', 'Одна из строк не относится к этому распознаванию.');
            }

            $unconfirmed = [];
            foreach ($changes as $change) {
                /** @var PriceExtractionRow $row */
                $row = $rows[$change['id']];
                $this->applyCorrections($row, $change);
                $row->decision = $change['decision'];

                $accepted = $row->decision === PriceExtractionRow::DECISION_ACCEPTED;
                $vouched = $accepted && $row->needsConfirmation()
                    && (($change['confirm_unverified'] ?? false) || $row->confirmed_unverified);
                if ($accepted && $row->needsConfirmation() && ! $vouched) {
                    $unconfirmed[] = $row->id;
                }

                $row->confirmed_unverified = $vouched;
                $row->decided_at = $row->decision === PriceExtractionRow::DECISION_PENDING ? null : now();
                $row->save();
            }

            // All or nothing: the exception rolls the other rows back.
            if ($unconfirmed !== []) {
                throw new PriceExtractionException(
                    'unverified_row',
                    'Часть цен не подтверждена автоматической проверкой. Сверьте их с файлом и подтвердите по отдельности.',
                    422,
                    ['row_ids' => $unconfirmed],
                );
            }
        });
    }

    /**
     * Create the import from the accepted rows. Repeating the call returns the same import.
     *
     * @param array{organization_name:string, price_date?:?string, source_url?:?string, region_id?:?int, visibility?:?string, default_unit?:?string} $data
     * @throws PriceExtractionException
     */
    public function confirm(PriceExtraction $extraction, User $user, array $data): PriceImport
    {
        return DB::transaction(function () use ($extraction, $user, $data) {
            $current = PriceExtraction::query()->whereKey($extraction->id)->lockForUpdate()->firstOrFail();

            if ($current->price_import_id !== null) {
                return PriceImport::query()->findOrFail($current->price_import_id);
            }
            if (in_array($current->status, [PriceExtraction::STATUS_QUEUED, PriceExtraction::STATUS_PROCESSING], true)) {
                throw new PriceExtractionException('still_processing', 'Распознавание ещё не закончено.', 409);
            }

            $rows = PriceExtractionRow::query()
                ->select('price_extraction_rows.*')
                ->join('price_extraction_parts as parts', 'parts.id', '=', 'price_extraction_rows.part_id')
                ->where('price_extraction_rows.extraction_id', $current->id)
                ->where('price_extraction_rows.decision', PriceExtractionRow::DECISION_ACCEPTED)
                ->orderBy('parts.position')
                ->orderBy('price_extraction_rows.position')
                ->with('source')
                ->get();
            if ($rows->isEmpty()) {
                throw new PriceExtractionException('nothing_accepted', 'Не принято ни одной строки.');
            }

            $defaultUnit = trim((string) ($data['default_unit'] ?? '')) ?: null;
            $this->assertImportable($rows->all(), $defaultUnit);

            foreach ($rows as $row) {
                if ($row->finalUnit() === null) {
                    $row->edited_unit = $defaultUnit;
                }
            }

            // The evidence of a captured page is that very page, whatever address was typed.
            if ($current->source_kind === PriceExtraction::KIND_URL) {
                $data['source_url'] = $current->final_url;
                $data['price_date'] = $data['price_date'] ?? $current->captured_at?->toDateString();
            }

            // The first file that gave a price stands for the import; all of them become evidence.
            $primary = $rows->sortBy(fn (PriceExtractionRow $row) => $row->source->position)->first()->source;

            $import = $this->imports->createFromRecognition(
                $user,
                $data,
                $primary->file_path,
                $primary->storage_disk,
                $rows->map(fn (PriceExtractionRow $row) => [
                    'name' => $row->finalName(),
                    'value' => $row->finalPrice(),
                    'unit' => $row->finalUnit(),
                    'parsed_operation_hint' => $row->note,
                ])->all(),
            );

            $itemIds = $import->items()->orderBy('id')->pluck('id');
            foreach ($rows->values() as $index => $row) {
                $row->price_import_item_id = $itemIds[$index];
                $row->save();
            }

            $current->update(['price_import_id' => $import->id, 'confirmed_at' => now()]);

            return $import;
        }, 3);
    }

    /**
     * Remove a draft and free the storage of its files.
     *
     * @throws PriceExtractionException
     */
    public function delete(PriceExtraction $extraction): void
    {
        DB::transaction(function () use ($extraction) {
            $current = $this->lockOpenDraft((int) $extraction->id);

            // Locking the parts keeps a worker from taking one while it is being removed.
            $statuses = $current->parts()->lockForUpdate()->pluck('status');
            $capturing = $statuses->isEmpty() && $current->status === PriceExtraction::STATUS_PROCESSING;
            if ($capturing || $statuses->contains(PriceExtractionPart::STATUS_PROCESSING)) {
                throw new PriceExtractionException('still_processing', 'Дождитесь окончания распознавания.', 409);
            }

            // One by one: each deletion releases the file's storage reference.
            $current->sources()->get()->each->delete();
            $current->delete();
        }, 3);
    }

    /** A confirmed recognition is the evidence of an import and cannot change any more. */
    private function lockOpenDraft(int $extractionId): PriceExtraction
    {
        $extraction = PriceExtraction::query()->whereKey($extractionId)->lockForUpdate()->firstOrFail();

        if ($extraction->price_import_id !== null) {
            throw new PriceExtractionException(
                'already_confirmed',
                'По этому распознаванию уже создан импорт.',
                409,
                ['price_import_id' => $extraction->price_import_id],
            );
        }

        return $extraction;
    }

    private function applyCorrections(PriceExtractionRow $row, array $change): void
    {
        if (isset($change['name'])) {
            $name = trim((string) $change['name']);
            if ($name !== '') {
                $row->edited_name = $name === $row->name ? null : $name;
            }
        }
        if (isset($change['price'])) {
            $price = round((float) $change['price'], 4);
            $row->edited_price = abs($price - (float) $row->price) < 0.00005 ? null : $price;
        }
        if (isset($change['unit'])) {
            $unit = trim((string) $change['unit']);
            if ($unit !== '') {
                $row->edited_unit = $unit === $row->unit ? null : $unit;
            }
        }
    }

    /** @param list<PriceExtractionRow> $rows */
    private function assertImportable(array $rows, ?string $defaultUnit): void
    {
        $withoutUnit = $imprecise = [];
        foreach ($rows as $row) {
            if ($row->finalUnit() === null && $defaultUnit === null) {
                $withoutUnit[] = $row->id;
            }
            $price = $row->finalPrice();
            // An import keeps kopecks: silently rounding would break the link to the source.
            if (abs(round($price, 2) - $price) >= 0.00005 || $price > self::MAX_IMPORT_PRICE || round($price, 2) <= 0) {
                $imprecise[] = $row->id;
            }
        }

        if ($withoutUnit !== []) {
            throw new PriceExtractionException(
                'unit_required',
                'Укажите единицу у принятых строк или общую единицу.',
                422,
                ['row_ids' => $withoutUnit],
            );
        }
        if ($imprecise !== []) {
            throw new PriceExtractionException(
                'price_precision',
                'Цена в импорте хранится с точностью до копеек. Исправьте отмеченные строки.',
                422,
                ['row_ids' => $imprecise],
            );
        }
    }
}
