<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use App\Services\PriceImport\PriceTableReader;

/**
 * Strict reading of the model's answer. Rows without a name or a positive price are
 * skipped and counted. The answer text is never logged: it holds client prices.
 */
class PriceExtractionResponseParser
{
    // price_extraction_rows.price is decimal(14,4).
    private const MAX_PRICE = 9_999_999_999.0;

    /**
     * @return array{rows: list<array{name:string, price:float, price_text:string, unit:?string, note:?string, line:?int}>, skipped: int}
     * @throws PriceExtractionException when the answer is not the requested JSON
     */
    public function parse(string $content): array
    {
        $decoded = $this->decode($content);
        $raw = is_array($decoded) ? (array_is_list($decoded) ? $decoded : ($decoded['rows'] ?? null)) : null;

        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new PriceExtractionException('invalid_response', 'Модель вернула ответ в неожиданном формате.');
        }

        $limit = (int) config('price_extraction.max_rows_per_part');
        $rows = [];
        $skipped = 0;

        foreach ($raw as $item) {
            $row = is_array($item) ? $this->row($item) : null;
            if ($row === null || count($rows) >= $limit) {
                $skipped++;
                continue;
            }
            $rows[] = $row;
        }

        // Rows were returned but none is usable: that is a broken answer, not an empty price list.
        if ($rows === [] && $skipped > 0) {
            throw new PriceExtractionException('invalid_response', 'В ответе модели нет ни одной строки с названием и ценой.');
        }

        return ['rows' => $rows, 'skipped' => $skipped];
    }

    private function decode(string $content): mixed
    {
        $content = trim($content);
        $content = trim((string) preg_replace(['/^```(?:json)?/i', '/```$/'], '', $content));
        $decoded = json_decode($content, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        // Some models wrap the object in a sentence despite the instruction.
        $start = strpos($content, '{');
        $end = strrpos($content, '}');

        return $start === false || $end === false || $end <= $start
            ? null
            : json_decode(substr($content, $start, $end - $start + 1), true);
    }

    private function row(array $item): ?array
    {
        $name = $this->text($item['name'] ?? null, 255);
        $source = $item['price'] ?? null;
        $price = is_string($source) || is_int($source) || is_float($source) ? PriceTableReader::parsePrice($source) : null;

        if ($name === null || $price === null || $price > self::MAX_PRICE) {
            return null;
        }

        $line = $item['line'] ?? null;

        return [
            'name' => $name,
            'price' => $price,
            'price_text' => mb_substr(trim((string) $source), 0, 100),
            'unit' => $this->text($item['unit'] ?? null, 40),
            'note' => $this->text($item['note'] ?? null, 255),
            'line' => is_numeric($line) && (int) $line > 0 && (int) $line <= PriceTableReader::MAX_ROWS ? (int) $line : null,
        ];
    }

    private function text(mixed $value, int $length): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/\s+/u', ' ', mb_scrub((string) $value, 'UTF-8')));

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
