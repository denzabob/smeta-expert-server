<?php

namespace App\Services\PriceImport;

use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use RuntimeException;

/**
 * Reads a price list file (xlsx / xls / csv / txt) into rows of strings.
 * CSV: delimiter and encoding (UTF-8 / Windows-1251) are detected automatically.
 */
class PriceTableReader
{
    public const MAX_ROWS = 5000;
    public const MAX_COLUMNS = 40;

    /**
     * @return array{sheets: array<int, string>, sheet_index: int, rows: array<int, array<int, string>>, total_rows: int}
     */
    public function read(UploadedFile $file, int $sheetIndex = 0, int $maxRows = self::MAX_ROWS): array
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: '');

        return in_array($extension, ['xlsx', 'xls', 'ods'], true)
            ? $this->readSpreadsheet($file->getRealPath(), $sheetIndex, $maxRows)
            : $this->readDelimited((string) file_get_contents($file->getRealPath()), $maxRows);
    }

    /**
     * Parse a price cell: "1 159,20 руб.", "150р", "1,234.50", "₽ 99" → float; null when not a positive number.
     */
    public static function parsePrice(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return $value > 0 ? (float) $value : null;
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        // Keep digits and separators of the first number in the cell.
        if (!preg_match('/\d[\d\s\x{00A0}.,]*/u', $text, $match)) {
            return null;
        }

        $number = preg_replace('/[\s\x{00A0}]+/u', '', $match[0]);
        $number = rtrim($number, '.,');

        $lastComma = strrpos($number, ',');
        $lastDot = strrpos($number, '.');
        if ($lastComma !== false && $lastDot !== false) {
            // The later separator is the decimal one.
            $decimal = $lastComma > $lastDot ? ',' : '.';
            $thousands = $decimal === ',' ? '.' : ',';
            $number = str_replace($thousands, '', $number);
            $number = str_replace($decimal, '.', $number);
        } elseif ($lastComma !== false) {
            // "1,234" (thousands) vs "12,5" and "0,125" (decimal: no thousands group starts with 0)
            $number = preg_match('/^[1-9]\d{0,2}(,\d{3})+$/', $number) ? str_replace(',', '', $number) : str_replace(',', '.', $number);
        } elseif ($lastDot !== false && preg_match('/^\d{1,3}(\.\d{3}){2,}$/', $number)) {
            $number = str_replace('.', '', $number);
        }

        if (!is_numeric($number)) {
            return null;
        }

        $price = (float) $number;

        return $price > 0 ? round($price, 4) : null;
    }

    private function readSpreadsheet(string $path, int $sheetIndex, int $maxRows): array
    {
        try {
            $spreadsheet = IOFactory::load($path);
        } catch (\Throwable $exception) {
            throw new RuntimeException('Не удалось прочитать файл Excel: ' . $exception->getMessage());
        }

        $sheets = [];
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $sheets[] = $sheet->getTitle();
        }

        $sheetIndex = max(0, min($sheetIndex, count($sheets) - 1));
        $sheet = $spreadsheet->getSheet($sheetIndex);
        $highestRow = $sheet->getHighestDataRow();
        $highestColumn = min(
            Coordinate::columnIndexFromString($sheet->getHighestDataColumn()),
            self::MAX_COLUMNS,
        );

        $rows = [];
        for ($row = 1; $row <= min($highestRow, $maxRows); $row++) {
            $cells = [];
            for ($column = 1; $column <= $highestColumn; $column++) {
                $cells[] = $this->cellText($sheet->getCell(Coordinate::stringFromColumnIndex($column) . $row));
            }
            $rows[] = $cells;
        }

        return [
            'sheets' => $sheets,
            'sheet_index' => $sheetIndex,
            'rows' => $this->trimRows($rows),
            'total_rows' => $highestRow,
        ];
    }

    private function cellText($cell): string
    {
        try {
            $value = $cell->getCalculatedValue();
        } catch (\Throwable) {
            $value = $cell->getValue();
        }

        if ($value instanceof RichText) {
            $value = $value->getPlainText();
        }

        if (is_float($value)) {
            return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
        }

        return trim((string) ($value ?? ''));
    }

    private function readDelimited(string $content, int $maxRows): array
    {
        if ($content === '') {
            throw new RuntimeException('Файл импорта пустой.');
        }

        // Strip UTF-8 BOM; convert Windows-1251 (typical for Excel CSV exports in Russian).
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1251');
        }

        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];
        $delimiter = $this->detectDelimiter(array_slice($lines, 0, 20));

        $rows = [];
        foreach ($lines as $line) {
            if (count($rows) >= $maxRows) {
                break;
            }
            if (trim($line) === '') {
                continue;
            }
            $rows[] = array_map(
                fn ($cell) => trim((string) $cell),
                array_slice(str_getcsv($line, $delimiter, '"', '\\'), 0, self::MAX_COLUMNS),
            );
        }

        return [
            'sheets' => [],
            'sheet_index' => 0,
            'rows' => $this->trimRows($rows),
            'total_rows' => count($rows),
        ];
    }

    /**
     * @param array<int, string> $lines
     */
    private function detectDelimiter(array $lines): string
    {
        $best = ';';
        $bestScore = -1;

        foreach (["\t", ';', ','] as $candidate) {
            $counts = array_values(array_filter(
                array_map(fn ($line) => substr_count($line, $candidate), array_filter($lines, fn ($l) => trim($l) !== '')),
                fn ($count) => $count > 0,
            ));
            if ($counts === []) {
                continue;
            }
            // Present in most lines, with a stable count among them (title lines have none),
            // and giving more columns ("Цена, руб." must not make the comma win over ";").
            $average = array_sum($counts) / count($counts);
            $score = count($counts) * 10 - (max($counts) - min($counts)) * 5 + $average;
            if ($score > $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * Drop fully empty rows and trailing empty columns; pad rows to the same width.
     *
     * @param array<int, array<int, string>> $rows
     * @return array<int, array<int, string>>
     */
    private function trimRows(array $rows): array
    {
        $rows = array_values(array_filter($rows, fn ($row) => implode('', $row) !== ''));
        $width = 0;
        foreach ($rows as $row) {
            for ($i = count($row) - 1; $i >= 0; $i--) {
                if ($row[$i] !== '') {
                    $width = max($width, $i + 1);
                    break;
                }
            }
        }

        return array_map(fn ($row) => array_pad(array_slice($row, 0, $width), $width, ''), $rows);
    }
}
