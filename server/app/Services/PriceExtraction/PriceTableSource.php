<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use App\Services\PriceImport\PriceColumnMapper;
use App\Services\PriceImport\PriceTableReader;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * One sheet of a price table, split into blocks small enough for one model call.
 *
 * A line number is the 1-based position among the non-empty rows of the sheet. Every
 * block after the first repeats the heading rows as context.
 */
class PriceTableSource
{
    private const MAX_CELL_CHARS = 200;
    private const MAX_CONTEXT_ROWS = 15;

    public function __construct(
        private readonly PriceTableReader $reader,
        private readonly PriceColumnMapper $mapper,
    ) {}

    /**
     * @return array{sheet_name: ?string, parts: list<array{context: list<array{line:int, cells:list<string>}>, lines: list<array{line:int, cells:list<string>}>}>}
     * @throws PriceExtractionException
     */
    public function read(UploadedFile $file, int $sheetIndex = 0): array
    {
        try {
            $table = $this->reader->read($file, $sheetIndex);
        } catch (RuntimeException $exception) {
            throw new PriceExtractionException('unreadable_file', $exception->getMessage());
        }

        $rows = array_map(
            fn (array $row) => array_map(fn (string $cell) => $this->cell($cell), array_values($row)),
            $table['rows'],
        );

        if ($rows === []) {
            throw new PriceExtractionException('empty_file', 'В файле нет заполненных строк.');
        }

        $maxRows = (int) config('price_extraction.max_table_rows');
        if (count($rows) > $maxRows || $table['total_rows'] > PriceTableReader::MAX_ROWS) {
            throw new PriceExtractionException(
                'table_too_large',
                "Для распознавания подходит таблица до {$maxRows} строк. Разделите файл на части.",
            );
        }

        $characters = array_sum(array_map(fn (array $row) => mb_strlen(implode('', $row)), $rows));
        if ($characters > (int) config('price_extraction.max_table_chars')) {
            throw new PriceExtractionException('table_too_large', 'В таблице слишком много текста. Разделите файл на части.');
        }

        $lines = [];
        foreach ($rows as $index => $cells) {
            $lines[] = ['line' => $index + 1, 'cells' => $cells];
        }
        $headerRows = min($this->mapper->detectHeaderRow($rows) + 1, self::MAX_CONTEXT_ROWS);

        $parts = [];
        foreach (array_chunk($lines, max(1, (int) config('price_extraction.rows_per_part'))) as $number => $chunk) {
            $parts[] = [
                'context' => $number === 0 ? [] : array_slice($lines, 0, $headerRows),
                'lines' => $chunk,
            ];
        }

        return [
            'sheet_name' => $table['sheets'][$table['sheet_index']] ?? null,
            'parts' => $parts,
        ];
    }

    /** One line per row: separators and line breaks inside a cell would break the layout. */
    private function cell(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', mb_scrub($value, 'UTF-8')));

        return mb_substr(str_replace('|', '/', $value), 0, self::MAX_CELL_CHARS);
    }
}
