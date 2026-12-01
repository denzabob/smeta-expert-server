<?php

namespace App\Services\PriceImport;

use App\Models\Operation;
use App\Models\OperationPrice;
use App\Models\PriceImport;
use App\Models\PriceImportItem;
use Illuminate\Support\Collection;

/**
 * Operation suggestions for price-import rows:
 * 1. previous bindings of a row with the same name (same organization first);
 * 2. own operations with a similar name;
 * 3. shared catalog operations when no own operation fits.
 */
class ImportMatchSuggester
{
    public const SCORE_PREVIOUS_SAME_ORGANIZATION = 100;
    public const SCORE_PREVIOUS = 90;
    /** Suggestions at or above this score can be bound in bulk. */
    public const CONFIDENT_SCORE = 90;
    private const MIN_NAME_SCORE = 40;

    public function __construct(private readonly PriceColumnMapper $mapper) {}

    /**
     * @param Collection<int, PriceImportItem> $items
     * @return array<int, array<int, array<string, mixed>>> keyed by item id
     */
    public function suggest(PriceImport $import, Collection $items, int $userId): array
    {
        $pending = $items->where('status', PriceImportItem::STATUS_PENDING);
        if ($pending->isEmpty()) {
            return [];
        }

        $ownOperations = Operation::query()
            ->where('user_id', $userId)
            ->where('origin', 'user')
            ->get(['id', 'name', 'search_name', 'unit', 'catalog_operation_id'])
            ->keyBy('id');

        $previous = $this->previousBindings($import, $userId, $ownOperations->keys()->all());
        $catalog = null;
        $result = [];

        foreach ($pending as $item) {
            $key = Operation::normalizeSearchName((string) $item->name);
            $suggestions = [];

            foreach ($previous[$key] ?? [] as $operationId => $sameOrganization) {
                $operation = $ownOperations->get($operationId);
                if ($operation) {
                    $suggestions[$operationId] = $this->ownSuggestion(
                        $operation,
                        $item,
                        $sameOrganization ? self::SCORE_PREVIOUS_SAME_ORGANIZATION : self::SCORE_PREVIOUS,
                        $sameOrganization ? 'previous_same_organization' : 'previous',
                    );
                }
            }

            $tokens = $this->tokens($key);
            foreach ($ownOperations as $operation) {
                if (isset($suggestions[$operation->id])) {
                    continue;
                }
                $score = $this->similarity($tokens, $this->tokens((string) ($operation->search_name ?: Operation::normalizeSearchName($operation->name))));
                if ($score >= self::MIN_NAME_SCORE) {
                    $suggestions[$operation->id] = $this->ownSuggestion($operation, $item, $score, 'name');
                }
            }

            $suggestions = collect($suggestions)
                ->sortByDesc(fn (array $s) => [$s['score'], $s['unit_status'] === 'same' ? 1 : 0])
                ->take(3)
                ->values()
                ->all();

            $best = $suggestions[0]['score'] ?? 0;
            if ($best < 70) {
                $catalog ??= Operation::query()
                    ->inCatalog()
                    ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $userId))
                    ->limit(2000)
                    ->get(['id', 'name', 'search_name', 'unit', 'visibility']);
                $suggestions = array_merge($suggestions, $this->catalogSuggestions($catalog, $tokens, $item, $ownOperations));
            }

            if ($suggestions !== []) {
                $result[$item->id] = $suggestions;
            }
        }

        return $result;
    }

    /**
     * Normalized row name => [operation_id => same organization?] from the user's linked rows.
     *
     * @param array<int> $ownOperationIds
     * @return array<string, array<int, bool>>
     */
    private function previousBindings(PriceImport $import, int $userId, array $ownOperationIds): array
    {
        if ($ownOperationIds === []) {
            return [];
        }

        $organizationKey = $import->organization_name ? $this->mapper->organizationKey($import->organization_name) : null;

        $rows = PriceImportItem::query()
            ->join('price_imports', 'price_imports.id', '=', 'price_import_items.import_id')
            ->where('price_imports.user_id', $userId)
            ->where('price_import_items.status', PriceImportItem::STATUS_LINKED)
            ->whereIn('price_import_items.operation_id', $ownOperationIds)
            ->where('price_import_items.import_id', '!=', $import->id)
            ->orderByDesc('price_import_items.id')
            ->limit(5000)
            ->get(['price_import_items.name', 'price_import_items.operation_id', 'price_imports.organization_name']);

        $bindings = [];
        foreach ($rows as $row) {
            $name = Operation::normalizeSearchName((string) $row->name);
            $sameOrganization = $organizationKey !== null
                && $row->organization_name
                && $this->mapper->organizationKey($row->organization_name) === $organizationKey;
            $current = $bindings[$name][(int) $row->operation_id] ?? false;
            $bindings[$name][(int) $row->operation_id] = $current || $sameOrganization;
        }

        return $bindings;
    }

    /**
     * @param Collection<int, Operation> $catalog
     * @param Collection<int, Operation> $ownOperations
     * @return array<int, array<string, mixed>>
     */
    private function catalogSuggestions(Collection $catalog, array $tokens, PriceImportItem $item, Collection $ownOperations): array
    {
        $linkedCopies = $ownOperations->filter(fn (Operation $o) => $o->catalog_operation_id !== null)
            ->keyBy('catalog_operation_id');

        return $catalog
            ->map(fn (Operation $operation) => [
                'operation' => $operation,
                'score' => $this->similarity($tokens, $this->tokens((string) ($operation->search_name ?: Operation::normalizeSearchName($operation->name)))),
            ])
            ->filter(fn (array $row) => $row['score'] >= self::MIN_NAME_SCORE && !$linkedCopies->has($row['operation']->id))
            ->sortByDesc('score')
            ->take(2)
            ->map(fn (array $row) => [
                'operation_id' => null,
                'catalog_operation_id' => $row['operation']->id,
                'name' => $row['operation']->name,
                'unit' => $row['operation']->unit,
                'reason' => 'catalog',
                'score' => $row['score'],
                'unit_status' => $this->unitStatus($item->unit, $row['operation']->unit),
                'curated' => $row['operation']->visibility === Operation::VISIBILITY_CURATED,
            ])
            ->values()
            ->all();
    }

    private function ownSuggestion(Operation $operation, PriceImportItem $item, int $score, string $reason): array
    {
        return [
            'operation_id' => $operation->id,
            'catalog_operation_id' => null,
            'name' => $operation->name,
            'unit' => $operation->unit,
            'reason' => $reason,
            'score' => $score,
            'unit_status' => $this->unitStatus($item->unit, $operation->unit),
        ];
    }

    /**
     * same: units match; sheet: per-sheet price for an operation in m²; factor: needs a factor.
     */
    public function unitStatus(?string $itemUnit, ?string $operationUnit): string
    {
        $from = OperationPrice::normalizeUnit($itemUnit);
        $to = OperationPrice::normalizeUnit($operationUnit);

        if ($from === $to) {
            return 'same';
        }

        return in_array($from, ['лист', 'листа', 'листов', 'sheet'], true) && $to === 'м²' ? 'sheet' : 'factor';
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $normalized): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $normalized) ?: [];

        return array_values(array_unique(array_filter($words, fn ($word) => mb_strlen($word) >= 2 || ctype_digit($word))));
    }

    /**
     * Dice coefficient of word sets (0–100), with word stems so "раскрой"/"раскроя" match.
     *
     * @param array<int, string> $a
     * @param array<int, string> $b
     */
    private function similarity(array $a, array $b): int
    {
        if ($a === [] || $b === []) {
            return 0;
        }

        $stem = fn (string $word) => ctype_digit($word) ? $word : mb_substr($word, 0, max(3, mb_strlen($word) - 2));
        $a = array_unique(array_map($stem, $a));
        $b = array_unique(array_map($stem, $b));
        $common = count(array_intersect($a, $b));

        return (int) round(200 * $common / (count($a) + count($b)));
    }
}
