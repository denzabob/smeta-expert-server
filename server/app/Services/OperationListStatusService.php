<?php

namespace App\Services;

use App\Models\Material;
use App\Models\Operation;
use App\Models\OperationApplicationRule;
use App\Models\OperationPrice;
use App\Models\OperationPriceObservation;
use App\Models\OperationPriceSource;
use App\Models\PriceListVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Per-operation status for the operations list, computed in bulk:
 * - the price used when a project has no price policy and no project price list;
 * - how many prices of the operation exist in the price base (used by price policies);
 * - when the operation is applied automatically (the same rules the calculator loads);
 * - problems that keep a calculation row from being priced or applied.
 */
class OperationListStatusService
{
    public const RULE_STATE_AUTOMATIC = 'automatic';
    public const RULE_STATE_DISABLED = 'disabled';
    public const RULE_STATE_MANUAL = 'manual';

    public const ISSUE_UNIT_MISMATCH = 'unit_mismatch';
    public const ISSUE_RULE_UNIT_INVALID = 'rule_unit_invalid';
    public const ISSUE_RULE_MATERIALS_MISSING = 'rule_materials_missing';

    private const MATERIAL_NAMES_LIMIT = 2;

    public function __construct(
        private readonly OperationPricingSummaryService $pricingSummaries,
    ) {}

    /**
     * @return array<int, array<string, mixed>> one entry per own or system operation
     */
    public function build(int $userId): array
    {
        $operations = Operation::query()
            ->ownOrSystem($userId)
            ->get(['id', 'user_id', 'operation_kind', 'unit', 'visibility', 'catalog_operation_id'])
            ->keyBy('id');

        if ($operations->isEmpty()) {
            return [];
        }

        $operationIds = $operations->keys()->map(fn ($id) => (int) $id)->all();

        $summaries = $this->pricingSummaries->getSummariesForOperations($operationIds, null, $userId);
        $sourcesCount = OperationPriceSource::query()
            ->whereIn('operation_id', $operationIds)
            ->selectRaw('operation_id, COUNT(*) as total')
            ->groupBy('operation_id')
            ->pluck('total', 'operation_id');
        $baseCounts = $this->basePriceCounts($operations, $userId);
        $rules = $this->effectiveRules($operationIds, $userId);
        $materials = $this->ruleMaterials($rules);

        return $operations
            ->map(function (Operation $operation) use ($summaries, $sourcesCount, $baseCounts, $rules, $materials) {
                $summary = $summaries[$operation->id] ?? null;
                $price = $summary['effective_price'] ?? null;
                $source = $summary['effective_source'] ?? null;
                $operationRules = $rules->get($operation->id, collect());
                $enabled = $operationRules->filter(fn (OperationApplicationRule $rule) => $rule->is_enabled)->values();

                return [
                    'operation_id' => (int) $operation->id,
                    'price' => $price,
                    'unit' => $source['unit'] ?? null,
                    'price_origin' => $price !== null ? ($source['mode'] ?? null) : null,
                    'price_source_name' => $price !== null ? ($source['name'] ?? null) : null,
                    'sources_count' => (int) ($sourcesCount[$operation->id] ?? 0),
                    'base_prices_count' => (int) ($baseCounts[$operation->id] ?? 0),
                    'rule_state' => match (true) {
                        $enabled->isNotEmpty() => self::RULE_STATE_AUTOMATIC,
                        $operationRules->isNotEmpty() => self::RULE_STATE_DISABLED,
                        default => self::RULE_STATE_MANUAL,
                    },
                    'rules' => $enabled
                        ->map(fn (OperationApplicationRule $rule) => $this->describeRule($rule, $materials))
                        ->all(),
                    'issues' => $this->issues($operation, $enabled, $price !== null ? ($source['unit'] ?? null) : null, $materials),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Prices of each operation's catalog pool that a price policy could use: visible to
     * the user, convertible to a calculation unit and not from a superseded price list.
     *
     * @param Collection<int, Operation> $operations keyed by id
     * @return array<int, int>
     */
    private function basePriceCounts(Collection $operations, int $userId): array
    {
        $catalogIdByOperation = $operations
            ->map(fn (Operation $operation) => $operation->catalog_operation_id
                ?? ($operation->isInCatalog() ? $operation->id : null))
            ->filter();

        $linkedByCatalog = $catalogIdByOperation->isEmpty()
            ? collect()
            : Operation::query()
                ->whereIn('catalog_operation_id', $catalogIdByOperation->values()->unique()->all())
                ->get(['id', 'catalog_operation_id'])
                ->groupBy('catalog_operation_id');

        $pools = [];
        foreach ($operations as $operationId => $operation) {
            $pool = [(int) $operationId];
            $catalogId = $catalogIdByOperation->get($operationId);
            if ($catalogId !== null) {
                $pool[] = (int) $catalogId;
                foreach ($linkedByCatalog->get($catalogId, []) as $linked) {
                    $pool[] = (int) $linked->id;
                }
            }
            $pools[$operationId] = array_unique($pool);
        }

        $counts = OperationPriceObservation::query()
            ->visibleTo($userId)
            ->whereIn('operation_id', array_values(array_unique(array_merge(...array_values($pools)))))
            ->where(function (Builder $query) {
                $query->whereNotNull('price_per_unit')
                    ->orWhere('conversion_method', OperationPriceObservation::CONVERSION_SHEET_AREA);
            })
            ->where(function (Builder $query) {
                $query->where('origin', '!=', OperationPriceObservation::ORIGIN_PRICE_LIST)
                    ->orWhereNull('price_list_version_id')
                    ->orWhereHas('priceListVersion', fn (Builder $version) => $version
                        ->where('status', PriceListVersion::STATUS_ACTIVE));
            })
            ->selectRaw('operation_id, COUNT(*) as total')
            ->groupBy('operation_id')
            ->pluck('total', 'operation_id');

        return array_map(
            fn (array $pool) => array_sum(array_map(fn (int $id) => (int) ($counts[$id] ?? 0), $pool)),
            $pools,
        );
    }

    /**
     * Automatic rules per operation as the calculator sees them: the user's own rules
     * (enabled or not) replace the system rules of an operation.
     *
     * @param array<int> $operationIds
     * @return Collection<int, Collection<int, OperationApplicationRule>>
     */
    private function effectiveRules(array $operationIds, int $userId): Collection
    {
        return OperationApplicationRule::query()
            ->where('mode', OperationApplicationRule::MODE_AUTOMATIC)
            ->whereIn('operation_id', $operationIds)
            ->where(fn (Builder $query) => $query->whereNull('user_id')->orWhere('user_id', $userId))
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->groupBy('operation_id')
            ->map(function (Collection $rules) use ($userId) {
                $own = $rules->filter(fn (OperationApplicationRule $rule) => (int) $rule->user_id === $userId);

                return ($own->isNotEmpty() ? $own : $rules)->values();
            });
    }

    /**
     * @param Collection<int, Collection<int, OperationApplicationRule>> $rules
     * @return Collection<int, Material> keyed by id
     */
    private function ruleMaterials(Collection $rules): Collection
    {
        $ids = $rules->flatten(1)
            ->flatMap(fn (OperationApplicationRule $rule) => $rule->materialIds())
            ->unique()
            ->values()
            ->all();

        return $ids === []
            ? collect()
            : Material::query()->whereIn('id', $ids)->get(['id', 'name'])->keyBy('id');
    }

    private function describeRule(OperationApplicationRule $rule, Collection $materials): array
    {
        $materialIds = $rule->materialIds();
        $thickness = $rule->conditions_json['thickness'] ?? [];

        return [
            'applies_to' => $rule->applies_to,
            'material_type' => $rule->material_type,
            'material_names' => collect($materialIds)
                ->map(fn (int $id) => $materials->get($id)?->name)
                ->filter()
                ->take(self::MATERIAL_NAMES_LIMIT)
                ->values()
                ->all(),
            'materials_count' => count($materialIds),
            'thickness_min' => isset($thickness['min']) ? (float) $thickness['min'] : null,
            'thickness_max' => isset($thickness['max']) ? (float) $thickness['max'] : null,
            'quantity_source' => $rule->quantity_source,
            'pricing_unit' => $rule->pricing_unit,
        ];
    }

    /**
     * @param Collection<int, OperationApplicationRule> $enabled
     * @return array<int, array{code: string, expected?: string|null, actual?: string|null}>
     */
    private function issues(Operation $operation, Collection $enabled, ?string $priceUnit, Collection $materials): array
    {
        $issues = [];

        foreach ($enabled as $rule) {
            if (!OperationApplicationRule::isPricingUnitAllowedForOperationKind($operation->operation_kind, $rule->pricing_unit)) {
                $issues[self::ISSUE_RULE_UNIT_INVALID] = [
                    'code' => self::ISSUE_RULE_UNIT_INVALID,
                    'actual' => $rule->pricing_unit,
                ];
            }

            $materialIds = $rule->materialIds();
            if ($rule->applies_to === OperationApplicationRule::APPLIES_TO_MATERIAL_ID
                && $materials->only($materialIds)->isEmpty()) {
                $issues[self::ISSUE_RULE_MATERIALS_MISSING] = ['code' => self::ISSUE_RULE_MATERIALS_MISSING];
            }
        }

        // The calculator rejects a row whose price unit differs from the pricing unit.
        $expected = OperationPrice::normalizeUnit($enabled->first()?->pricing_unit ?: $operation->unit);
        $actual = OperationPrice::normalizeUnit($priceUnit);
        if ($expected !== null && $actual !== null && $expected !== $actual) {
            $issues[self::ISSUE_UNIT_MISMATCH] = [
                'code' => self::ISSUE_UNIT_MISMATCH,
                'expected' => $expected,
                'actual' => $actual,
            ];
        }

        return array_values($issues);
    }
}
