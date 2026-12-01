<?php

namespace App\Services;

use App\Evidence\CaptureMethod;
use App\Evidence\SourceType;
use App\Models\EvidenceLink;
use App\Models\EvidenceRecord;
use App\Models\GenericEvidenceAsset;
use App\Models\Operation;
use App\Models\OperationPrice;
use App\Models\OperationPriceObservation;
use App\Models\PriceExtraction;
use App\Models\PriceExtractionRow;
use App\Models\PriceExtractionSource;
use App\Models\PriceImport;
use App\Models\PriceImportItem;
use App\Models\PriceImportSession;
use App\Models\PriceListVersion;
use App\Models\UserSettings;
use App\Services\Storage\AccountFileStorage;
use App\Services\Storage\ObjectStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Operation price observations and the shared price base.
 *
 * Price pool of an operation: the catalog entry it belongs to (itself when it is a
 * catalog entry, its catalog_operation_id when linked) plus every operation linked
 * to that entry. A user sees their own observations of the pool and the shared
 * observations of others. An operation outside the catalog has a pool of one.
 */
class OperationPriceObservationService
{
    public const LINK_TYPE = 'operation_price_observation';
    public const MARKET_HINT_MIN_ACCOUNTS = 3;

    private const SHEET_UNITS = ['лист', 'лист.', 'листа', 'листов', 'sheet', 'sheets'];

    public function __construct(private readonly AccountFileStorage $accountFiles) {}

    /**
     * @return array<int>
     */
    public function poolOperationIds(Operation $operation): array
    {
        $catalogId = $operation->catalog_operation_id
            ?? ($operation->isInCatalog() ? $operation->id : null);

        if ($catalogId === null) {
            return [(int) $operation->id];
        }

        return Operation::query()
            ->where('id', $catalogId)
            ->orWhere('catalog_operation_id', $catalogId)
            ->pluck('id')
            ->push((int) $operation->id)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, OperationPriceObservation>
     */
    public function visibleFor(Operation $operation, int $userId): Collection
    {
        return OperationPriceObservation::query()
            ->with(['region:id,name', 'evidenceRecord.assets'])
            ->whereIn('operation_id', $this->poolOperationIds($operation))
            ->visibleTo($userId)
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param array{
     *     organization_name:string, price:float|int|string, source_unit:string,
     *     conversion_factor?:float|int|string|null, observed_at?:string|null, region_id?:int|null,
     *     visibility?:string|null, source_url?:string|null, note?:string|null, currency?:string|null
     * } $data
     * @param array<int, UploadedFile> $files
     */
    public function createManual(Operation $operation, int $userId, array $data, array $files = []): OperationPriceObservation
    {
        $sourceUrl = isset($data['source_url']) && trim((string) $data['source_url']) !== ''
            ? trim((string) $data['source_url'])
            : null;

        if ($sourceUrl === null && $files === []) {
            throw ValidationException::withMessages([
                'source_url' => ['Приложите доказательство цены: ссылку на источник, файл прайса или скриншот.'],
            ]);
        }

        $conversion = $this->conversion(
            $operation,
            (float) $data['price'],
            (string) $data['source_unit'],
            $data['conversion_factor'] ?? null,
        );

        $regionId = $data['region_id'] ?? UserSettings::query()->where('user_id', $userId)->value('region_id');
        $visibility = ($data['visibility'] ?? null) === OperationPriceObservation::VISIBILITY_PRIVATE
            ? OperationPriceObservation::VISIBILITY_PRIVATE
            : OperationPriceObservation::VISIBILITY_SHARED;
        $uuid = (string) Str::uuid();
        $uploads = $this->accountFiles->prepareUploads('evidence-records/' . $uuid, $files, $userId);

        return $this->accountFiles->commit($uploads, function () use (
            $operation, $userId, $data, $files, $uploads, $uuid, $sourceUrl, $conversion, $regionId, $visibility
        ) {
            $record = EvidenceRecord::create([
                'uuid' => $uuid,
                'cost_component' => 'operation',
                'source_type' => $sourceUrl !== null ? SourceType::SUPPLIER_WEBSITE : SourceType::DOCUMENT,
                'capture_method' => $files !== [] ? CaptureMethod::FILE_UPLOAD : CaptureMethod::MANUAL_ENTRY,
                'verification_status' => 'pending',
                'source_url' => $sourceUrl,
                'observed_price' => (float) $data['price'],
                'currency' => $data['currency'] ?? 'RUB',
                'observed_at' => $data['observed_at'] ?? now(),
                'extracted_name' => mb_substr($operation->name, 0, 255),
                'metadata_json' => array_filter([
                    'organization_name' => $data['organization_name'],
                    'operation_observation_visibility' => $visibility,
                    'justification_text' => $data['note'] ?? null,
                ], fn ($value) => $value !== null),
                'created_by' => $userId,
            ]);

            foreach ($files as $index => $file) {
                GenericEvidenceAsset::create([
                    'uuid' => (string) Str::uuid(),
                    'evidence_record_id' => $record->id,
                    'asset_type' => str_starts_with((string) $file->getMimeType(), 'image/') ? 'screenshot' : 'document',
                    'file_path' => $uploads[$index]->path(),
                    'storage_disk' => ObjectStorage::DISK,
                    'original_filename' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType(),
                    'file_size' => $file->getSize(),
                    'sha256' => hash_file('sha256', $file->getRealPath()),
                    'uploaded_by' => $userId,
                ]);
            }

            $observation = OperationPriceObservation::create([
                'operation_id' => $operation->id,
                'observed_by_user_id' => $userId,
                'visibility' => $visibility,
                'origin' => OperationPriceObservation::ORIGIN_MANUAL,
                'organization_name' => $data['organization_name'],
                'source_price' => (float) $data['price'],
                'source_unit' => trim((string) $data['source_unit']),
                'currency' => $data['currency'] ?? 'RUB',
                'conversion_method' => $conversion['method'],
                'conversion_factor' => $conversion['factor'],
                'price_per_unit' => $conversion['price_per_unit'],
                'region_id' => $regionId,
                'observed_at' => $data['observed_at'] ?? now(),
                'source_url' => $sourceUrl,
                'evidence_record_id' => $record->id,
                'is_documented' => true,
                'note' => $data['note'] ?? null,
            ]);

            EvidenceLink::create([
                'evidence_record_id' => $record->id,
                'linkable_type' => self::LINK_TYPE,
                'linkable_id' => $observation->id,
                'relation_type' => 'primary',
            ]);

            return $observation;
        });
    }

    /**
     * Mirror a price-list row linked to an operation into the price base.
     *
     * Called from OperationPrice model events (link, unlink, update, delete) and from the
     * import with an explicit visibility. An existing observation keeps its owner and
     * visibility unless they are passed explicitly; a new one belongs to the supplier's
     * owner and is shared by default.
     */
    public function syncFromOperationPrice(OperationPrice $price, ?int $userId = null, ?string $visibility = null): ?OperationPriceObservation
    {
        $existing = OperationPriceObservation::query()->where('operation_price_id', $price->id)->first();

        if ($price->operation_id === null) {
            if ($existing) {
                $this->deleteWithLinks($existing);
            }

            return null;
        }

        $price->loadMissing(['priceListVersion.priceList.supplier', 'supplier', 'operation']);
        $version = $price->priceListVersion;
        $factor = $price->conversion_factor !== null ? (float) $price->conversion_factor : 1.0;
        $sourcePrice = $price->source_price !== null && (float) $price->source_price > 0
            ? (float) $price->source_price
            : (float) $price->price_per_internal_unit;

        $ownerId = $userId
            ?? $existing?->observed_by_user_id
            ?? $price->supplier?->user_id
            ?? $version?->priceList?->supplier?->user_id;
        $resolvedVisibility = $visibility
            ?? $existing?->visibility
            ?? OperationPriceObservation::VISIBILITY_SHARED;

        return OperationPriceObservation::query()->updateOrCreate(
            ['operation_price_id' => $price->id],
            [
                'operation_id' => $price->operation_id,
                'observed_by_user_id' => $ownerId,
                'visibility' => $resolvedVisibility === OperationPriceObservation::VISIBILITY_PRIVATE
                    ? OperationPriceObservation::VISIBILITY_PRIVATE
                    : OperationPriceObservation::VISIBILITY_SHARED,
                'origin' => OperationPriceObservation::ORIGIN_PRICE_LIST,
                'organization_name' => mb_substr((string) ($price->supplier?->name ?? $version?->priceList?->supplier?->name ?? 'Поставщик'), 0, 255),
                'supplier_id' => $price->supplier_id,
                'price_list_version_id' => $price->price_list_version_id,
                'source_price' => $sourcePrice,
                'source_unit' => mb_substr((string) ($price->source_unit ?: $price->operation?->unit ?: 'шт.'), 0, 50),
                'currency' => $price->currency ?: 'RUB',
                'conversion_method' => abs($factor - 1.0) > 0.0000005
                    ? OperationPriceObservation::CONVERSION_DECLARED
                    : OperationPriceObservation::CONVERSION_IDENTITY,
                'conversion_factor' => $factor,
                'price_per_unit' => (float) $price->price_per_internal_unit,
                'observed_at' => $version?->effective_date ?? $version?->captured_at ?? now(),
                'source_url' => $version?->source_url,
                'is_documented' => $this->versionIsDocumented($version),
            ],
        );
    }

    /**
     * A price-list version is documented when it keeps its own file or URL, or when the
     * import session that filled it kept the uploaded file.
     */
    private function versionIsDocumented(?PriceListVersion $version): bool
    {
        if ($version === null) {
            return false;
        }

        return !empty($version->file_path)
            || !empty($version->source_url)
            || PriceImportSession::query()
                ->where('price_list_version_id', $version->id)
                ->whereNotNull('file_path')
                ->exists();
    }

    /**
     * Price-base observation for a price-import row linked to an operation.
     * The whole import shares one evidence record (its file and/or link).
     */
    public function syncFromImportItem(PriceImportItem $item, Operation $operation, int $userId, ?array $conversion = null): OperationPriceObservation
    {
        $conversion ??= ['method' => OperationPriceObservation::CONVERSION_IDENTITY, 'factor' => 1.0, 'price_per_unit' => (float) $item->value];
        $import = $item->import()->firstOrFail();
        $evidenceRecordId = $this->importEvidenceRecordId($import, $userId);
        $documented = !empty($import->file_path) || !empty($import->source_url);

        $attributes = [
            'operation_id' => $operation->id,
            'observed_by_user_id' => $userId,
            'visibility' => $import->visibility === OperationPriceObservation::VISIBILITY_PRIVATE
                ? OperationPriceObservation::VISIBILITY_PRIVATE
                : OperationPriceObservation::VISIBILITY_SHARED,
            'origin' => OperationPriceObservation::ORIGIN_IMPORT,
            'organization_name' => mb_substr((string) ($import->organization_name ?: 'Импорт прайса'), 0, 255),
            'source_price' => (float) $item->value,
            'source_unit' => trim((string) $item->unit),
            'currency' => 'RUB',
            'conversion_method' => $conversion['method'],
            'conversion_factor' => $conversion['factor'],
            'price_per_unit' => $conversion['price_per_unit'],
            'region_id' => $import->region_id,
            'observed_at' => $import->price_date ?? $import->created_at ?? now(),
            'source_url' => $import->source_url,
            'evidence_record_id' => $evidenceRecordId,
            'is_documented' => $documented,
            // Set only for recognized prices a person corrected or vouched for.
            'correction_note' => PriceExtractionRow::query()->where('price_import_item_id', $item->id)->first()?->correctionNote(),
        ];

        $observation = $item->observation_id
            ? OperationPriceObservation::query()->find($item->observation_id)
            : null;

        if ($observation) {
            $observation->update($attributes);
        } else {
            $observation = OperationPriceObservation::create($attributes);
            if ($evidenceRecordId !== null) {
                EvidenceLink::create([
                    'evidence_record_id' => $evidenceRecordId,
                    'linkable_type' => self::LINK_TYPE,
                    'linkable_id' => $observation->id,
                    'relation_type' => 'primary',
                ]);
            }
        }

        return $observation;
    }

    public function forgetImportItem(PriceImportItem $item): void
    {
        if ($item->observation_id === null) {
            return;
        }

        $observation = OperationPriceObservation::query()->find($item->observation_id);
        if ($observation) {
            $this->deleteWithLinks($observation);
        }
    }

    /**
     * One evidence record per import: the uploaded price list file (referenced, not
     * copied) and/or the link to the price list. Null when the import has neither.
     */
    private function importEvidenceRecordId(PriceImport $import, int $userId): ?int
    {
        if ($import->evidence_record_id !== null) {
            return (int) $import->evidence_record_id;
        }

        if (empty($import->file_path) && empty($import->source_url)) {
            return null;
        }

        $extraction = PriceExtraction::query()->where('price_import_id', $import->id)->first();
        // A page captured by the server, unlike a price list the user uploaded.
        $page = $extraction?->source_kind === PriceExtraction::KIND_URL;

        $record = EvidenceRecord::create([
            'uuid' => (string) Str::uuid(),
            'cost_component' => 'operation',
            'source_type' => $import->file_path && ! $page ? SourceType::DOCUMENT : SourceType::SUPPLIER_WEBSITE,
            'capture_method' => match (true) {
                $page => CaptureMethod::AUTO_SCRAPE,
                (bool) $import->file_path => CaptureMethod::FILE_UPLOAD,
                default => CaptureMethod::MANUAL_ENTRY,
            },
            'verification_status' => 'pending',
            'source_url' => $import->source_url,
            'currency' => 'RUB',
            'observed_at' => $import->price_date ?? $import->created_at ?? now(),
            'metadata_json' => array_filter([
                'organization_name' => $import->organization_name,
                'operation_observation_visibility' => $import->visibility,
                'price_import_id' => $import->id,
                'price_extraction_id' => $extraction?->id,
                'page_requested_url' => $page ? $extraction->source_url : null,
                'page_captured_at' => $page ? $extraction->captured_at?->toIso8601String() : null,
                'page_title' => $page ? $extraction->page_title : null,
            ], fn ($value) => $value !== null),
            'created_by' => $userId,
        ]);

        foreach ($this->importEvidenceFiles($import, $extraction) as $file) {
            GenericEvidenceAsset::create([
                'uuid' => (string) Str::uuid(),
                'evidence_record_id' => $record->id,
                'uploaded_by' => $userId,
                // An uploaded price list opens only for its owner, even for shared prices.
                // A snapshot of a public page is visible with the price it proves.
                'metadata_json' => [($page ? 'price_page_snapshot' : 'price_import_file') => true, 'price_import_id' => $import->id],
            ] + $file);
        }

        $import->forceFill(['evidence_record_id' => $record->id])->save();

        return (int) $record->id;
    }

    /**
     * Stored files proving an import's prices (referenced, not copied): the uploaded price
     * list, or every recognized file that gave one of the imported rows.
     *
     * @return array<int, array<string, mixed>>
     */
    private function importEvidenceFiles(PriceImport $import, ?PriceExtraction $extraction): array
    {
        $title = 'Прайс ' . ($import->organization_name ?: '#' . $import->id);

        if ($extraction !== null) {
            $page = $extraction->source_kind === PriceExtraction::KIND_URL;
            $imported = PriceExtractionRow::query()
                ->where('extraction_id', $extraction->id)
                ->whereNotNull('price_import_item_id')
                ->select('source_id');
            $sources = PriceExtractionSource::query()
                ->where('extraction_id', $extraction->id)
                // Of a captured page: the screens with imported prices and the page text.
                ->where(fn ($query) => $query->whereIn('id', $imported)
                    ->when($page, fn ($query) => $query->orWhere('mime_type', 'text/plain')))
                ->orderBy('position')
                ->get();
            $several = $sources->count() > 1;

            return $sources->map(function (PriceExtractionSource $source) use ($title, $several, $page) {
                $extension = strtolower((string) pathinfo($source->file_path, PATHINFO_EXTENSION));
                $name = match (true) {
                    ! $page => $title . ($several ? ', файл ' . $source->position : ''),
                    $source->mime_type === 'text/plain' => $title . ', текст страницы',
                    default => $title . ', экран ' . $source->position,
                };

                return [
                    'asset_type' => str_starts_with($source->mime_type, 'image/') ? 'screenshot' : 'document',
                    'file_path' => $source->file_path,
                    'storage_disk' => $source->storage_disk,
                    // Not the uploaded file name: it can show up in other users' reports.
                    'original_filename' => $name . ($extension ? '.' . $extension : ''),
                    'mime_type' => $source->mime_type,
                    'file_size' => $source->file_size,
                    'sha256' => $source->sha256,
                ];
            })->all();
        }

        if (!$import->file_path) {
            return [];
        }

        $extension = strtolower((string) pathinfo($import->file_path, PATHINFO_EXTENSION));

        return [[
            'asset_type' => 'document',
            'file_path' => $import->file_path,
            'storage_disk' => $import->storage_disk ?: ObjectStorage::DISK,
            'original_filename' => $title . ($extension ? '.' . $extension : ''),
            'mime_type' => match ($extension) {
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'xls' => 'application/vnd.ms-excel',
                'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
                'csv' => 'text/csv',
                default => 'text/plain',
            },
        ]];
    }

    public function forgetOperationPrice(OperationPrice $price): void
    {
        $existing = OperationPriceObservation::query()->where('operation_price_id', $price->id)->first();
        if ($existing) {
            $this->deleteWithLinks($existing);
        }
    }

    public function delete(OperationPriceObservation $observation, int $userId): void
    {
        $this->ensureOwner($observation, $userId);

        if ($observation->origin === OperationPriceObservation::ORIGIN_PRICE_LIST && $observation->operation_price_id !== null) {
            throw ValidationException::withMessages([
                'observation' => ['Цена из прайса удаляется вместе со строкой прайса. Можно сделать её личной.'],
            ]);
        }

        $this->deleteWithLinks($observation);
    }

    private function deleteWithLinks(OperationPriceObservation $observation): void
    {
        EvidenceLink::query()
            ->where('linkable_type', self::LINK_TYPE)
            ->where('linkable_id', $observation->id)
            ->delete();
        $observation->delete();
    }

    public function setVisibility(OperationPriceObservation $observation, int $userId, string $visibility): OperationPriceObservation
    {
        $this->ensureOwner($observation, $userId);

        $observation->forceFill(['visibility' => $visibility])->save();

        if ($observation->evidenceRecord) {
            $metadata = $observation->evidenceRecord->metadata_json ?? [];
            $metadata['operation_observation_visibility'] = $visibility;
            $observation->evidenceRecord->forceFill(['metadata_json' => $metadata])->save();
        }

        return $observation->fresh();
    }

    /**
     * Reference price from other accounts' shared observations of the pool. Shown only
     * when at least MARKET_HINT_MIN_ACCOUNTS distinct accounts contributed, so no single
     * account's price can be inferred. Never used in calculations by itself.
     */
    public function marketHint(Operation $operation, int $userId): ?array
    {
        $unit = OperationPrice::normalizeUnit($operation->unit);

        $observations = OperationPriceObservation::query()
            ->whereIn('operation_id', $this->poolOperationIds($operation))
            ->where('visibility', OperationPriceObservation::VISIBILITY_SHARED)
            ->whereNotNull('price_per_unit')
            ->whereNotNull('observed_by_user_id')
            ->where('observed_by_user_id', '!=', $userId)
            ->with('operation:id,unit')
            ->get()
            ->filter(fn (OperationPriceObservation $o) => OperationPrice::normalizeUnit($o->operation?->unit) === $unit);

        $accounts = $observations->pluck('observed_by_user_id')->unique()->count();
        if ($accounts < self::MARKET_HINT_MIN_ACCOUNTS) {
            return null;
        }

        $values = $observations->map(fn ($o) => (float) $o->price_per_unit)->sort()->values();
        $count = $values->count();
        $median = $count % 2 === 0
            ? ($values[$count / 2 - 1] + $values[$count / 2]) / 2
            : $values[intdiv($count, 2)];

        return [
            'unit' => $operation->unit,
            'accounts' => $accounts,
            'sources' => $count,
            'min' => round($values->first(), 2),
            'max' => round($values->last(), 2),
            'mean' => round($values->avg(), 2),
            'median' => round($median, 2),
        ];
    }

    public function format(OperationPriceObservation $observation, int $userId): array
    {
        $assets = $observation->evidenceRecord?->assets ?? collect();

        return [
            'id' => $observation->id,
            'operation_id' => $observation->operation_id,
            'organization_name' => $observation->organization_name,
            'origin' => $observation->origin,
            'visibility' => $observation->visibility,
            'is_own' => (int) $observation->observed_by_user_id === $userId,
            'source_price' => (float) $observation->source_price,
            'source_unit' => $observation->source_unit,
            'currency' => $observation->currency,
            'conversion_method' => $observation->conversion_method,
            'conversion_factor' => $observation->conversion_factor !== null ? (float) $observation->conversion_factor : null,
            'price_per_unit' => $observation->price_per_unit !== null ? (float) $observation->price_per_unit : null,
            'region' => $observation->region ? ['id' => $observation->region->id, 'name' => $observation->region->name] : null,
            'observed_at' => $observation->observed_at?->toDateString(),
            'age_days' => $observation->observed_at ? (int) $observation->observed_at->diffInDays(now()) : null,
            'source_url' => $observation->source_url,
            'is_documented' => (bool) $observation->is_documented,
            'note' => $observation->note,
            'correction_note' => $observation->correction_note,
            'evidence_assets' => $assets->map(fn (GenericEvidenceAsset $asset) => [
                'id' => $asset->id,
                'name' => $asset->original_filename,
                'mime_type' => $asset->mime_type,
                'url' => '/api/generic-evidence-assets/' . $asset->id . '/file',
            ])->values()->all(),
        ];
    }

    /**
     * @return array{method:string, factor:float|null, price_per_unit:float|null}
     */
    private function conversion(Operation $operation, float $price, string $sourceUnit, mixed $declaredFactor): array
    {
        $source = OperationPrice::normalizeUnit($sourceUnit);
        $target = OperationPrice::normalizeUnit($operation->unit);
        $factor = is_numeric($declaredFactor) && (float) $declaredFactor > 0 ? (float) $declaredFactor : null;

        if ($factor !== null && abs($factor - 1.0) > 0.0000005) {
            return [
                'method' => OperationPriceObservation::CONVERSION_DECLARED,
                'factor' => $factor,
                'price_per_unit' => round($price / $factor, 4),
            ];
        }

        if ($source === $target) {
            return [
                'method' => OperationPriceObservation::CONVERSION_IDENTITY,
                'factor' => 1.0,
                'price_per_unit' => round($price, 4),
            ];
        }

        if (in_array($source, self::SHEET_UNITS, true) && $target === 'м²') {
            return [
                'method' => OperationPriceObservation::CONVERSION_SHEET_AREA,
                'factor' => null,
                'price_per_unit' => null,
            ];
        }

        throw ValidationException::withMessages([
            'conversion_factor' => [sprintf(
                'Единица источника «%s» отличается от единицы операции «%s». Укажите, сколько «%s» в одной «%s».',
                $sourceUnit,
                $operation->unit,
                $operation->unit,
                $sourceUnit,
            )],
        ]);
    }

    private function ensureOwner(OperationPriceObservation $observation, int $userId): void
    {
        if ((int) $observation->observed_by_user_id !== $userId) {
            abort(403, 'Можно изменять только свои цены.');
        }
    }
}
