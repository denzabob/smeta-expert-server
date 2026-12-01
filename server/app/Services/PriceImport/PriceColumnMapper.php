<?php

namespace App\Services\PriceImport;

use Illuminate\Support\Facades\DB;

/**
 * Column mapping of a price table: detects the header row, suggests columns from
 * header words, remembers the mapping per organization and turns rows into items.
 *
 * Fields: name (required), price (required), unit, note.
 * A mapping is {field: column index}; a profile stores {field: header text, index}.
 */
class PriceColumnMapper
{
    public const FIELDS = ['name', 'price', 'unit', 'note'];

    private const KEYWORDS = [
        'name' => ['наименование', 'название', 'операция', 'услуга', 'работа', 'вид работ', 'номенклатура', 'товар', 'позиция', 'name'],
        'price' => ['цена', 'стоимость', 'тариф', 'расценка', 'руб', '₽', 'price', 'cost'],
        'unit' => ['ед. изм', 'ед.изм', 'единица', 'ед', 'изм', 'unit'],
        'note' => ['артикул', 'код', 'примечание', 'описание', 'комментарий', 'sku'],
    ];

    /**
     * @param array<int, array<int, string>> $rows
     */
    public function detectHeaderRow(array $rows): int
    {
        foreach (array_slice($rows, 0, 15, true) as $index => $row) {
            $hits = 0;
            foreach (['name', 'price', 'unit'] as $field) {
                if ($this->columnByKeywords($row, $field) !== null) {
                    $hits++;
                }
            }
            if ($hits >= 2) {
                return (int) $index;
            }
        }

        return 0;
    }

    /**
     * Suggest a mapping: the organization's remembered profile first, header words otherwise.
     *
     * @param array<int, array<int, string>> $rows
     * @return array{mapping: array<string, int|null>, header_row_index: int, default_unit: ?string, source: ?string, profile: ?array}
     */
    public function suggest(array $rows, int $userId, ?string $organizationName): array
    {
        $profile = $organizationName ? $this->findProfile($userId, $organizationName) : null;

        if ($profile !== null) {
            $headerRow = min((int) $profile->header_row_index, max(0, count($rows) - 1));
            $headers = $rows[$headerRow] ?? [];
            $mapping = [];
            foreach (self::FIELDS as $field) {
                $saved = json_decode((string) $profile->mapping_json, true)[$field] ?? null;
                $mapping[$field] = $saved === null ? null : $this->resolveSavedColumn($headers, $saved);
            }

            if ($mapping['name'] !== null && $mapping['price'] !== null) {
                return [
                    'mapping' => $mapping,
                    'header_row_index' => $headerRow,
                    'default_unit' => $profile->default_unit,
                    'source' => 'profile',
                    'profile' => [
                        'organization_name' => $profile->organization_name,
                        'last_used_at' => $profile->last_used_at,
                    ],
                ];
            }
        }

        $headerRow = $this->detectHeaderRow($rows);
        $headers = $rows[$headerRow] ?? [];
        $mapping = [];
        $taken = [];
        foreach (self::FIELDS as $field) {
            $column = $this->columnByKeywords($headers, $field, $taken);
            if ($field === 'price' && $column === null) {
                $column = $this->mostNumericColumn($rows, $headerRow, $taken);
            }
            $mapping[$field] = $column;
            if ($column !== null) {
                $taken[] = $column;
            }
        }

        $found = array_filter($mapping, fn ($column) => $column !== null);

        return [
            'mapping' => $mapping,
            'header_row_index' => $headerRow,
            'default_unit' => null,
            'source' => $found === [] ? null : 'headers',
            'profile' => null,
        ];
    }

    /**
     * Rows below the header turned into import items; rows without a name or price are skipped.
     *
     * @param array<int, array<int, string>> $rows
     * @param array<string, int|null> $mapping
     * @return array{items: array<int, array{name:string, value:float, unit:string, parsed_operation_hint:?string}>, skipped: int}
     */
    public function toItems(array $rows, array $mapping, int $headerRowIndex, ?string $defaultUnit): array
    {
        $items = [];
        $skipped = 0;

        foreach (array_slice($rows, $headerRowIndex + 1) as $row) {
            $name = trim((string) ($row[$mapping['name'] ?? -1] ?? ''));
            $price = PriceTableReader::parsePrice($row[$mapping['price'] ?? -1] ?? null);
            $unit = trim((string) (isset($mapping['unit']) && $mapping['unit'] !== null ? ($row[$mapping['unit']] ?? '') : ''));
            $unit = $unit !== '' ? $unit : (string) ($defaultUnit ?? '');
            $note = isset($mapping['note']) && $mapping['note'] !== null ? trim((string) ($row[$mapping['note']] ?? '')) : '';

            if ($name === '' || $price === null || $unit === '') {
                $skipped++;
                continue;
            }

            $items[] = [
                'name' => mb_substr($name, 0, 255),
                'value' => $price,
                'unit' => mb_substr($unit, 0, 40),
                'parsed_operation_hint' => $note !== '' ? mb_substr($note, 0, 255) : null,
            ];
        }

        return ['items' => $items, 'skipped' => $skipped];
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, int|null> $mapping
     */
    public function rememberProfile(
        int $userId,
        string $organizationName,
        array $headers,
        array $mapping,
        int $headerRowIndex,
        ?string $sheetName,
        ?string $defaultUnit,
    ): void {
        $saved = [];
        foreach (self::FIELDS as $field) {
            $column = $mapping[$field] ?? null;
            $saved[$field] = $column === null ? null : [
                'header' => trim((string) ($headers[$column] ?? '')),
                'index' => (int) $column,
            ];
        }

        DB::table('price_import_profiles')->updateOrInsert(
            ['user_id' => $userId, 'organization_key' => $this->organizationKey($organizationName)],
            [
                'organization_name' => mb_substr(trim($organizationName), 0, 255),
                'mapping_json' => json_encode($saved, JSON_UNESCAPED_UNICODE),
                'header_row_index' => $headerRowIndex,
                'sheet_name' => $sheetName,
                'default_unit' => $defaultUnit,
                'last_used_at' => now(),
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }

    public function organizationKey(string $organizationName): string
    {
        $key = mb_strtolower(trim($organizationName), 'UTF-8');
        $key = preg_replace('/[«»"\'.,]+/u', '', $key);
        // Legal form prefixes ("ООО", "ИП", ...) as separate words; \b does not work for Cyrillic.
        $key = preg_replace('/(^|\s)(ооо|ип|ао|зао|оао|пао)(?=\s|$)/u', ' ', $key);

        return mb_substr(trim(preg_replace('/\s+/u', ' ', $key)), 0, 255);
    }

    private function findProfile(int $userId, string $organizationName): ?object
    {
        return DB::table('price_import_profiles')
            ->where('user_id', $userId)
            ->where('organization_key', $this->organizationKey($organizationName))
            ->first();
    }

    /**
     * @param array<int, string> $headers
     * @param array{header?: string, index?: int} $saved
     */
    private function resolveSavedColumn(array $headers, array $saved): ?int
    {
        $header = mb_strtolower(trim((string) ($saved['header'] ?? '')), 'UTF-8');
        if ($header !== '') {
            foreach ($headers as $index => $text) {
                if (mb_strtolower(trim((string) $text), 'UTF-8') === $header) {
                    return (int) $index;
                }
            }
        }

        $index = $saved['index'] ?? null;

        return $header === '' && $index !== null && array_key_exists($index, $headers) ? (int) $index : null;
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, int> $exclude
     */
    private function columnByKeywords(array $headers, string $field, array $exclude = []): ?int
    {
        foreach (self::KEYWORDS[$field] as $keyword) {
            foreach ($headers as $index => $text) {
                if (in_array($index, $exclude, true)) {
                    continue;
                }
                $normalized = mb_strtolower(trim((string) $text), 'UTF-8');
                if ($normalized === '') {
                    continue;
                }
                // Short keywords ("ед", "руб") must be whole words.
                $matches = mb_strlen($keyword) <= 3
                    ? preg_match('/(^|[^\p{L}])' . preg_quote($keyword, '/') . '([^\p{L}]|$)/u', $normalized) === 1
                    : str_contains($normalized, $keyword);
                if ($matches) {
                    return (int) $index;
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, array<int, string>> $rows
     * @param array<int, int> $exclude
     */
    private function mostNumericColumn(array $rows, int $headerRow, array $exclude): ?int
    {
        $sample = array_slice($rows, $headerRow + 1, 20);
        $best = null;
        $bestCount = 0;
        $width = count($rows[$headerRow] ?? []);

        for ($column = 0; $column < $width; $column++) {
            if (in_array($column, $exclude, true)) {
                continue;
            }
            $count = count(array_filter($sample, fn ($row) => PriceTableReader::parsePrice($row[$column] ?? null) !== null));
            if ($count > $bestCount) {
                $best = $column;
                $bestCount = $count;
            }
        }

        return $bestCount >= max(1, (int) floor(count($sample) / 2)) ? $best : null;
    }
}
