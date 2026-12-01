<?php

namespace App\Services;

use App\Models\Operation;
use App\Models\OperationPrice;
use App\Models\OperationPriceSource;
use App\Services\OperationPriceObservationService;
use App\Services\PriceImport\PriceColumnMapper;
use App\Services\PriceImport\PriceTableReader;
use App\Models\PriceImport;
use App\Models\PriceImportItem;
use App\Models\User;
use App\Services\Storage\ObjectStorage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class PriceImportService
{
    public function __construct(private readonly ObjectStorage $storage) {}

    public function create(User $user, array $validated, ?UploadedFile $file = null): PriceImport
    {
        $accountFiles = app(\App\Services\Storage\AccountFileStorage::class);
        $upload = $file ? $accountFiles->prepareUploaded('price-imports/foundation', $file, (int) $user->id) : null;
        $storedPath = $upload?->path();

        try {
            return $accountFiles->commit($upload ? [$upload] : [], function () use ($user, $validated, $file, $storedPath) {
            $importType = $file ? PriceImport::TYPE_EXCEL : PriceImport::TYPE_MANUAL;

            $priceImport = PriceImport::create([
                'user_id' => $user->id,
                'type' => $importType,
                'status' => PriceImport::STATUS_PENDING,
                'file_path' => $storedPath,
                'storage_disk' => $storedPath ? ObjectStorage::DISK : null,
                // Price-base fields: who, when, where the prices come from, and their visibility.
                'organization_name' => isset($validated['organization_name']) ? trim((string) $validated['organization_name']) ?: null : null,
                'price_date' => $validated['price_date'] ?? null,
                'source_url' => $validated['source_url'] ?? null,
                'region_id' => $validated['region_id'] ?? null,
                'visibility' => ($validated['visibility'] ?? null) === 'private' ? 'private' : 'shared',
            ]);

            $items = $file
                ? $this->fileItems($user, $file, $validated)
                : $this->normalizeManualItems($validated['items'] ?? []);

            foreach ($items as $item) {
                PriceImportItem::create([
                    'import_id' => $priceImport->id,
                    'operation_id' => null,
                    'name' => $item['name'],
                    'value' => $item['value'],
                    'unit' => $item['unit'],
                    'parsed_operation_hint' => $item['parsed_operation_hint'] ?? null,
                    'status' => PriceImportItem::STATUS_PENDING,
                ]);
            }

            $priceImport->update([
                'status' => PriceImport::STATUS_PROCESSED,
            ]);

            return $priceImport->fresh('items');
            });
        } catch (\Throwable $exception) {
            throw $exception;
        }
    }

    /**
     * An import of reviewed recognition rows. Its files are already stored and accounted
     * to the user; the import refers to the first of them.
     *
     * @param array<string, mixed> $data organization_name, price_date, source_url, region_id, visibility
     * @param array<int, array{name:string, value:float, unit:string, parsed_operation_hint:?string}> $items
     */
    public function createFromRecognition(User $user, array $data, string $filePath, string $storageDisk, array $items): PriceImport
    {
        return DB::transaction(function () use ($user, $data, $filePath, $storageDisk, $items) {
            $priceImport = PriceImport::create([
                'user_id' => $user->id,
                'type' => PriceImport::TYPE_AI,
                'status' => PriceImport::STATUS_PROCESSED,
                'file_path' => $filePath,
                'storage_disk' => $storageDisk,
                'organization_name' => trim((string) $data['organization_name']),
                'price_date' => $data['price_date'] ?? null,
                'source_url' => $data['source_url'] ?? null,
                'region_id' => $data['region_id'] ?? null,
                'visibility' => ($data['visibility'] ?? null) === 'private' ? 'private' : 'shared',
            ]);

            foreach ($items as $item) {
                PriceImportItem::create([
                    'import_id' => $priceImport->id,
                    'operation_id' => null,
                    'name' => $item['name'],
                    'value' => $item['value'],
                    'unit' => $item['unit'],
                    'parsed_operation_hint' => $item['parsed_operation_hint'] ?? null,
                    'status' => PriceImportItem::STATUS_PENDING,
                ]);
            }

            return $priceImport->fresh('items');
        });
    }

    /**
     * Preview of a price list file: first rows and a suggested column mapping
     * (the organization's remembered profile, or header words).
     */
    public function preview(User $user, UploadedFile $file, int $sheetIndex = 0, ?string $organizationName = null): array
    {
        $table = app(PriceTableReader::class)->read($file, $sheetIndex, 200);
        $suggestion = app(PriceColumnMapper::class)->suggest($table['rows'], (int) $user->id, $organizationName);

        return [
            'sheets' => $table['sheets'],
            'sheet_index' => $table['sheet_index'],
            'rows' => array_slice($table['rows'], 0, 30),
            'total_rows' => $table['total_rows'],
            ...$suggestion,
        ];
    }

    /**
     * Items of an uploaded file: by the given column mapping (remembered for the
     * organization), by an automatic suggestion, or in the plain "name;price;unit" format.
     *
     * @return array<int, array{name:string,value:float,unit:string,parsed_operation_hint:?string}>
     */
    private function fileItems(User $user, UploadedFile $file, array $validated): array
    {
        $mapper = app(PriceColumnMapper::class);
        $hasMapping = isset($validated['mapping']['name'], $validated['mapping']['price']);

        try {
            $table = app(PriceTableReader::class)->read($file, (int) ($validated['sheet_index'] ?? 0));
        } catch (RuntimeException $exception) {
            if ($hasMapping) {
                throw $exception;
            }

            return $this->parseFileItems($file);
        }

        if ($hasMapping) {
            $mapping = [];
            foreach (PriceColumnMapper::FIELDS as $field) {
                $column = $validated['mapping'][$field] ?? null;
                $mapping[$field] = $column === null || $column === '' ? null : (int) $column;
            }
            $headerRow = (int) ($validated['header_row_index'] ?? 0);
            $defaultUnit = isset($validated['default_unit']) ? trim((string) $validated['default_unit']) ?: null : null;
        } else {
            $suggestion = $mapper->suggest($table['rows'], (int) $user->id, $validated['organization_name'] ?? null);
            $mapping = $suggestion['mapping'];
            $headerRow = $suggestion['header_row_index'];
            $defaultUnit = $suggestion['default_unit'];
        }

        $result = ($mapping['name'] ?? null) !== null && ($mapping['price'] ?? null) !== null
            ? $mapper->toItems($table['rows'], $mapping, $headerRow, $defaultUnit)
            : ['items' => [], 'skipped' => 0];

        if ($result['items'] === []) {
            if ($hasMapping) {
                throw new RuntimeException('По выбранным колонкам не найдено ни одной строки с названием, ценой и единицей.');
            }

            return $this->parseFileItems($file);
        }

        if ($hasMapping && !empty($validated['organization_name'])) {
            $mapper->rememberProfile(
                (int) $user->id,
                (string) $validated['organization_name'],
                $table['rows'][$headerRow] ?? [],
                $mapping,
                $headerRow,
                $table['sheets'][$table['sheet_index']] ?? null,
                $defaultUnit,
            );
        }

        return $result['items'];
    }

    public function bindItem(User $user, int $itemId, int $operationId, ?float $conversionFactor = null): PriceImportItem
    {
        return DB::transaction(function () use ($user, $itemId, $operationId, $conversionFactor) {
            $item = $this->findOwnedItem($user, $itemId);
            $operation = $this->findWritableOperation($user, $operationId);

            $conversion = $this->conversionFor($item, $operation, $conversionFactor);

            // Previous pricing (selected import source) needs a price in the operation unit;
            // a per-sheet price only makes sense per material, so it goes to the price base only.
            if ($conversion['price_per_unit'] !== null) {
                $source = OperationPriceSource::query()->create([
                    'operation_id' => $operation->id,
                    'type' => OperationPriceSource::TYPE_IMPORT,
                    'value' => $conversion['price_per_unit'],
                    'unit' => $conversion['method'] === 'identity' ? trim((string) $item->unit) : (string) $operation->unit,
                    'source_name' => $item->name,
                    'document_ref' => null,
                    'is_active' => false,
                    'created_at' => now(),
                ]);

                $source->activate();
            }

            $item->forceFill([
                'operation_id' => $operation->id,
                'status' => PriceImportItem::STATUS_LINKED,
            ])->save();

            // The linked row also enters the operation price base (evidence: the import file / link).
            $observation = app(OperationPriceObservationService::class)
                ->syncFromImportItem($item, $operation, (int) $user->id, $conversion);
            $item->forceFill(['observation_id' => $observation->id])->save();

            return $item->fresh(['import', 'operation']);
        });
    }

    /**
     * Bind pending rows whose best suggestion is a previous binding (confident) and whose
     * unit needs no factor. Rows that fail are left pending.
     *
     * @return array{bound: int, skipped: int}
     */
    public function bindSuggested(User $user, PriceImport $import): array
    {
        $items = $import->items()->get();
        $suggestions = app(\App\Services\PriceImport\ImportMatchSuggester::class)->suggest($import, $items, (int) $user->id);
        $bound = 0;
        $skipped = 0;

        foreach ($items->where('status', PriceImportItem::STATUS_PENDING) as $item) {
            $best = $suggestions[$item->id][0] ?? null;
            if ($best === null
                || $best['operation_id'] === null
                || $best['score'] < \App\Services\PriceImport\ImportMatchSuggester::CONFIDENT_SCORE
                || $best['unit_status'] === 'factor') {
                $skipped++;
                continue;
            }

            try {
                $this->bindItem($user, (int) $item->id, (int) $best['operation_id']);
                $bound++;
            } catch (\Throwable) {
                $skipped++;
            }
        }

        return ['bound' => $bound, 'skipped' => $skipped];
    }

    /**
     * @return array{method: string, factor: ?float, price_per_unit: ?float}
     */
    private function conversionFor(PriceImportItem $item, Operation $operation, ?float $conversionFactor): array
    {
        $itemUnit = OperationPrice::normalizeUnit($item->unit);
        $operationUnit = OperationPrice::normalizeUnit($operation->unit);
        $price = (float) $item->value;

        if ($itemUnit === $operationUnit) {
            return ['method' => 'identity', 'factor' => 1.0, 'price_per_unit' => $price];
        }

        if (in_array($itemUnit, ['лист', 'листа', 'листов', 'sheet'], true) && $operationUnit === 'м²') {
            return ['method' => 'sheet_area', 'factor' => null, 'price_per_unit' => null];
        }

        if ($conversionFactor !== null && $conversionFactor > 0) {
            return ['method' => 'declared', 'factor' => $conversionFactor, 'price_per_unit' => round($price / $conversionFactor, 4)];
        }

        throw new \App\Exceptions\ImportUnitMismatchException((string) $item->unit, (string) $operation->unit);
    }

    public function ignoreItem(User $user, int $itemId): PriceImportItem
    {
        $item = $this->findOwnedItem($user, $itemId);

        app(OperationPriceObservationService::class)->forgetImportItem($item);

        $item->forceFill([
            'operation_id' => null,
            'status' => PriceImportItem::STATUS_IGNORED,
            'observation_id' => null,
        ])->save();

        return $item->fresh(['import', 'operation']);
    }

    /**
     * @return array<int, array{name:string,value:float,unit:string,parsed_operation_hint:?string}>
     */
    private function parseFileItems(UploadedFile $file): array
    {
        $content = trim((string) $file->getContent());
        if ($content === '') {
            throw new RuntimeException('Файл импорта пустой.');
        }

        $rows = preg_split('/\r\n|\n|\r/', $content) ?: [];
        $items = [];

        foreach ($rows as $row) {
            $line = trim($row);
            if ($line === '') {
                continue;
            }

            $columns = $this->splitLine($line);
            if (count($columns) < 3) {
                continue;
            }

            $value = $this->normalizeNumericValue($columns[1] ?? null);
            if ($value === null) {
                continue;
            }

            $items[] = [
                'name' => trim((string) ($columns[0] ?? '')),
                'value' => $value,
                'unit' => trim((string) ($columns[2] ?? '')),
                'parsed_operation_hint' => isset($columns[3]) ? trim((string) $columns[3]) : null,
            ];
        }

        if ($items === []) {
            throw new RuntimeException('Не удалось распознать строки импорта.');
        }

        return $items;
    }

    /**
     * @param array<int, array{name:mixed,value:mixed,unit:mixed,parsed_operation_hint?:mixed}> $items
     * @return array<int, array{name:string,value:float,unit:string,parsed_operation_hint:?string}>
     */
    private function normalizeManualItems(array $items): array
    {
        $normalized = [];

        foreach ($items as $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $unit = trim((string) ($item['unit'] ?? ''));
            $value = $this->normalizeNumericValue($item['value'] ?? null);

            if ($name === '' || $unit === '' || $value === null) {
                continue;
            }

            $normalized[] = [
                'name' => $name,
                'value' => $value,
                'unit' => $unit,
                'parsed_operation_hint' => isset($item['parsed_operation_hint'])
                    ? trim((string) $item['parsed_operation_hint'])
                    : null,
            ];
        }

        if ($normalized === []) {
            throw new RuntimeException('Не удалось подготовить строки ручного импорта.');
        }

        return $normalized;
    }

    /**
     * @return array<int, string>
     */
    private function splitLine(string $line): array
    {
        if (str_contains($line, "\t")) {
            return array_map('trim', explode("\t", $line));
        }

        if (str_contains($line, ';')) {
            return array_map('trim', explode(';', $line));
        }

        return array_map('trim', explode(',', $line));
    }

    private function normalizeNumericValue(mixed $value): ?float
    {
        if (is_numeric($value)) {
            $numeric = (float) $value;
            return $numeric > 0 ? $numeric : null;
        }

        if (!is_string($value)) {
            return null;
        }

        $normalized = str_replace([' ', ','], ['', '.'], trim($value));
        if (!is_numeric($normalized)) {
            return null;
        }

        $numeric = (float) $normalized;

        return $numeric > 0 ? $numeric : null;
    }

    private function findOwnedItem(User $user, int $itemId): PriceImportItem
    {
        $item = PriceImportItem::query()
            ->whereKey($itemId)
            ->whereHas('import', fn ($query) => $query->where('user_id', $user->id))
            ->first();

        if (!$item) {
            throw (new ModelNotFoundException())->setModel(PriceImportItem::class, [$itemId]);
        }

        return $item;
    }

    private function findWritableOperation(User $user, int $operationId): Operation
    {
        $operation = Operation::query()->find($operationId);

        if (!$operation) {
            throw (new ModelNotFoundException())->setModel(Operation::class, [$operationId]);
        }

        if ($operation->origin !== 'user' || (int) $operation->user_id !== (int) $user->id) {
            throw new AuthorizationException('Нельзя привязать импорт к чужой операции.');
        }

        return $operation;
    }

}
