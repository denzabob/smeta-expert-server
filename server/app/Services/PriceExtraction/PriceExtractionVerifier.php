<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use App\Models\PriceExtractionRow;
use App\Services\PriceImport\PriceTableReader;

/**
 * Compares recognized table rows with the text that was sent to the model, so an invented
 * or misplaced price is marked. Screenshots have no text to compare with.
 */
class PriceExtractionVerifier
{
    /**
     * @param list<array{name:string, price:float, line:?int}> $rows
     * @param array{context: array, lines: array}|null $input the table block; null for a screenshot
     * @return list<array> rows with verification, source_line and source_excerpt
     */
    public function verify(array $rows, ?array $input): array
    {
        if ($input === null) {
            return array_map(fn (array $row) => $row + [
                'verification' => PriceExtractionRow::VERIFICATION_UNVERIFIABLE,
                'source_line' => null,
                'source_excerpt' => null,
            ], $rows);
        }

        $lines = array_column($input['lines'] ?? [], 'cells', 'line');
        $headerTokens = $this->tokens(implode(' ', array_map(
            fn (array $line) => implode(' ', $line['cells']),
            $input['context'] ?? [],
        )));

        return array_map(function (array $row) use ($lines, $headerTokens) {
            $cells = $row['line'] !== null ? ($lines[$row['line']] ?? null) : null;

            if ($cells !== null && $this->hasPrice($cells, $row['price'])
                && $this->nameMatches($row['name'], $cells, $headerTokens)) {
                $verification = PriceExtractionRow::VERIFICATION_CONFIRMED;
            } elseif (collect($lines)->contains(fn (array $other) => $this->hasPrice($other, $row['price']))) {
                $verification = PriceExtractionRow::VERIFICATION_MISMATCH;
            } else {
                $verification = PriceExtractionRow::VERIFICATION_NOT_FOUND;
            }

            return $row + [
                'verification' => $verification,
                'source_line' => $cells !== null ? $row['line'] : null,
                'source_excerpt' => $cells !== null ? implode(' | ', $cells) : null,
            ];
        }, $rows);
    }

    private function hasPrice(array $cells, float $price): bool
    {
        foreach ($cells as $cell) {
            $value = PriceTableReader::parsePrice($cell);
            if ($value !== null && abs($value - $price) < 0.00005) {
                return true;
            }
        }

        return false;
    }

    /** At least half of the name's words are in the row or the headings, one of them in the row. */
    private function nameMatches(string $name, array $cells, array $headerTokens): bool
    {
        $words = $this->tokens($name);
        if ($words === []) {
            return false;
        }
        $inRow = array_intersect($words, $this->tokens(implode(' ', $cells)));

        return $inRow !== []
            && count(array_unique([...$inRow, ...array_intersect($words, $headerTokens)])) * 2 >= count($words);
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        $text = str_replace('ё', 'е', mb_strtolower($text));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, fn (string $word) => mb_strlen($word) > 1)));
    }
}
