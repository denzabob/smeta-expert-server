<?php

declare(strict_types=1);

namespace App\Services\PriceExtraction;

use App\Models\PriceExtractionRow;
use App\Services\PriceImport\PriceTableReader;

/**
 * Compares recognized rows of a table or of a web page with the text that was sent to the
 * model, so an invented or misplaced price is marked. Screenshots have no text to compare
 * with.
 */
class PriceExtractionVerifier
{
    /** On a web page the name often stands a few lines above its price. */
    private const PAGE_NAME_LINES = 3;

    private const MAX_EXCERPT_CHARS = 600;

    private const NUMBER = '\d{1,3}(?:[ \x{00A0}\x{2009}\x{202F}]\d{3})+(?:[.,]\d+)?|\d+(?:[.,]\d+)*';

    private const CURRENCY = '(?:₽|руб(?:\.|лей|ля|ль)?|р\.)';

    /**
     * @param list<array{name:string, price:float, line:?int}> $rows
     * @param array{kind?: string, context: array, lines: array}|null $input a block of a table
     *        or of a page text; null for a screenshot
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

        $page = ($input['kind'] ?? null) === 'page';
        $lines = array_column($input['lines'] ?? [], 'cells', 'line');
        $headerTokens = $this->tokens(implode(' ', array_map(
            fn (array $line) => implode(' ', $line['cells']),
            $input['context'] ?? [],
        )));

        return array_map(function (array $row) use ($page, $lines, $headerTokens) {
            $cells = $row['line'] !== null ? ($lines[$row['line']] ?? null) : null;
            // The lines that may carry this row's name: the price line and, on a page,
            // the ones above it that belong to no other price.
            $block = $cells === null ? [] : ($page ? $this->block($lines, $row['line']) : [$cells]);

            if ($cells !== null && $this->hasPrice($cells, $row['price'], $page)
                && $this->nameMatches($row['name'], array_merge(...$block), $headerTokens)) {
                $verification = PriceExtractionRow::VERIFICATION_CONFIRMED;
            } elseif (collect($lines)->contains(fn (array $other) => $page
                ? $this->contains($this->numbers(implode(' | ', $other)), $row['price'])
                : $this->hasPrice($other, $row['price'], false))) {
                $verification = PriceExtractionRow::VERIFICATION_MISMATCH;
            } else {
                $verification = PriceExtractionRow::VERIFICATION_NOT_FOUND;
            }

            return $row + [
                'verification' => $verification,
                'source_line' => $cells !== null ? $row['line'] : null,
                'source_excerpt' => $cells !== null
                    ? $this->excerpt(
                        implode(' / ', array_map(fn (array $line) => implode(' | ', $line), $block)),
                        (string) ($row['price_text'] ?? ''),
                    )
                    : null,
            ];
        }, $rows);
    }

    /** A long paragraph is cut to the part around the price. */
    private function excerpt(string $text, string $priceText): string
    {
        if (mb_strlen($text) <= self::MAX_EXCERPT_CHARS) {
            return $text;
        }
        $at = $priceText === '' ? false : mb_strrpos($text, $priceText);
        $start = max(0, min(($at === false ? 0 : $at) - intdiv(self::MAX_EXCERPT_CHARS, 2), mb_strlen($text) - self::MAX_EXCERPT_CHARS));

        return ($start > 0 ? '…' : '') . mb_substr($text, $start, self::MAX_EXCERPT_CHARS)
            . ($start + self::MAX_EXCERPT_CHARS < mb_strlen($text) ? '…' : '');
    }

    private function hasPrice(array $cells, float $price, bool $page): bool
    {
        if ($page) {
            return $this->contains($this->pagePrices($cells), $price);
        }

        return $this->contains(array_map([PriceTableReader::class, 'parsePrice'], $cells), $price);
    }

    /** @param list<?float> $values */
    private function contains(array $values, float $price): bool
    {
        foreach ($values as $value) {
            if ($value !== null && abs($value - $price) < 0.00005) {
                return true;
            }
        }

        return false;
    }

    /**
     * Numbers of a page line that can be its price: those next to a currency and cells that
     * are only a number. A line with neither offers all its numbers, so that "16 мм" is not
     * taken for a price while "140 ₽" stands beside it.
     *
     * @return list<?float>
     */
    private function pagePrices(array $cells): array
    {
        $marked = $this->markedPrices($cells);

        return $marked !== [] ? $marked : $this->numbers(implode(' | ', $cells));
    }

    /** @return list<?float> */
    private function markedPrices(array $cells): array
    {
        $found = [];
        foreach ($cells as $cell) {
            if (preg_match('/^\s*(?:' . self::NUMBER . ')\s*$/u', $cell)) {
                $found[] = trim($cell);
            }
        }
        $line = implode(' | ', $cells);
        preg_match_all('/(' . self::NUMBER . ')\s*(?:\|\s*)?' . self::CURRENCY . '/ui', $line, $before);
        preg_match_all('/(?:₽|руб\.?)\s*(' . self::NUMBER . ')/ui', $line, $after);

        return array_map([PriceTableReader::class, 'parsePrice'], [...$found, ...$before[1], ...$after[1]]);
    }

    /** @return list<?float> */
    private function numbers(string $text): array
    {
        preg_match_all('/' . self::NUMBER . '/u', $text, $matches);

        return array_map([PriceTableReader::class, 'parsePrice'], $matches[0]);
    }

    /**
     * @param array<int, list<string>> $lines
     * @return list<list<string>> in page order, the price line last
     */
    private function block(array $lines, int $line): array
    {
        $block = [$lines[$line]];
        for ($above = $line - 1; $above >= $line - self::PAGE_NAME_LINES; $above--) {
            if (! isset($lines[$above]) || $this->markedPrices($lines[$above]) !== []) {
                break;
            }
            array_unshift($block, $lines[$above]);
        }

        return $block;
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
