<?php

namespace App\Services;

use App\Models\Material;
use App\Models\Operation;
use App\Models\OperationPrice;
use App\Models\OperationPriceObservation;
use App\Models\PriceListVersion;
use App\Models\Project;
use App\Models\ProjectOperationPrice;
use App\Models\ProjectPriceListVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Operation price for a project from the operation price base, by the project's
 * operation price policy (sources, age, region, evidence, aggregation, min sources).
 *
 * Candidates are the observations of the operation's catalog pool visible to the
 * project owner. Each candidate is converted to the pricing unit (per-sheet prices by
 * the sheet size of the position material); rejected candidates keep their reasons.
 *
 * Returns null when no candidate is eligible: the caller then uses the previous
 * operation pricing and marks the row as not backed by the price base.
 */
class OperationPolicyPriceResolver
{
    public const SOURCE_PROJECT_PRICE_LISTS = 'project_price_lists';
    public const SOURCE_OWN = 'own_observations';
    public const SOURCE_SHARED = 'shared_observations';

    public const SOURCES = [self::SOURCE_PROJECT_PRICE_LISTS, self::SOURCE_OWN, self::SOURCE_SHARED];

    private const SHEET_UNITS = ['лист', 'лист.', 'листа', 'листов', 'sheet', 'sheets'];

    /** @var array<string, Collection<int, OperationPriceObservation>> */
    private array $candidateCache = [];

    /** @var array<int, Material|null> */
    private array $materialCache = [];

    /** @var array<int, array<string, ProjectOperationPrice>> */
    private array $pinCache = [];

    /** @var array<int, array<int, ProjectOperationPrice>> */
    private array $exclusionCache = [];

    /** Pinned price differs from the current price by more than this share. */
    public const PIN_DRIFT_THRESHOLD = 0.10;

    /** @var array<int, array<int>> */
    private array $projectVersionCache = [];

    public function __construct(
        private readonly OperationPriceObservationService $observations,
        private readonly PriceAggregationService $aggregation,
    ) {}

    public function isEnabled(Project $project): bool
    {
        return (bool) ($project->operation_price_policy['enabled'] ?? false);
    }

    /**
     * @return array{
     *     price: float, unit: string, method: string, issues: array<int, string>,
     *     used: array<int, array<string, mixed>>, rejected: array<int, array<string, mixed>>,
     *     min: float, max: float, variation: float|null
     * }|null
     */
    public function resolve(Project $project, int $operationId, ?string $pricingUnit, ?Material $material = null): ?array
    {
        $policy = $project->operation_price_policy;
        $operation = Operation::query()->find($operationId);
        if (!$operation) {
            return null;
        }

        $targetUnit = OperationPrice::normalizeUnit($pricingUnit ?: $operation->unit);
        $evaluated = $this->candidates($project, $operation)
            ->map(fn (OperationPriceObservation $o) => $this->evaluate($project, $policy, $o, $targetUnit, $material))
            ->values()
            ->all();

        $eligible = array_values(array_filter($evaluated, fn (array $c) => $c['eligible']));
        $rejected = array_values(array_filter($evaluated, fn (array $c) => !$c['eligible']));

        if ($eligible === []) {
            return null;
        }

        $priority = array_flip($policy['sources']);
        usort($eligible, function (array $a, array $b) use ($priority) {
            return [$priority[$a['source']] ?? 99, $b['region_match'] ? 1 : 0, $b['observed_at'] ?? '', $b['id']]
                <=> [$priority[$b['source']] ?? 99, $a['region_match'] ? 1 : 0, $a['observed_at'] ?? '', $a['id']];
        });

        $method = (string) ($policy['aggregation'] ?? 'mean');
        $values = array_map(fn (array $c) => (float) $c['price'], $eligible);

        if ($method === 'single') {
            $used = [$eligible[0]];
            $price = (float) $eligible[0]['price'];
        } else {
            $used = $eligible;
            $price = (float) $this->aggregation->aggregate($values, $method, precision: 4)['aggregated'];
        }

        $usedValues = array_map(fn (array $c) => (float) $c['price'], $used);
        $variation = $this->variation($usedValues);
        $issues = [];
        if (count($eligible) < max(1, (int) ($policy['min_sources'] ?? 1))) {
            $issues[] = 'insufficient_sources';
        }
        if ($variation !== null && $variation > (float) ($policy['max_variation'] ?? 0.33)) {
            $issues[] = 'high_variation';
        }
        if (array_filter($used, fn (array $c) => !$c['is_documented'])) {
            $issues[] = 'unverified_sources';
        }

        return [
            'price' => round($price, 4),
            'unit' => $targetUnit ?? (string) $operation->unit,
            'method' => $method,
            'issues' => $issues,
            'used' => array_map(fn (array $c) => $this->publicCandidate($c), $used),
            'rejected' => array_map(fn (array $c) => $this->publicCandidate($c), $rejected),
            'min' => round(min($usedValues), 4),
            'max' => round(max($usedValues), 4),
            'variation' => $variation !== null ? round($variation, 4) : null,
        ];
    }

    /**
     * Price of one smeta row (operation + rule) by the project policy.
     *
     * The row quantity is split by position material (material_quantities) because a
     * per-sheet price depends on the sheet size. A part without an eligible price in the
     * base uses the previous pricing ($legacyPrice) and is marked as such.
     *
     * @param array<string, mixed> $entry  operation_id, tariff_operation_id, quantity, pricing_unit|unit, material_quantities
     * @return array{cost_per_unit: float|null, total: float|null, unit: string|null, unit_mismatch: bool, is_valid: bool, pricing: array}|null
     *         null when the policy is disabled for the project
     */
    public function priceEntry(Project $project, array $entry, ?float $legacyPrice, ?string $legacyUnit): ?array
    {
        $operationId = (int) ($entry['tariff_operation_id'] ?? $entry['operation_id']);
        $pins = $this->pinsFor($project);
        $enabled = $this->isEnabled($project);

        if (!$enabled && !$this->hasPins($pins, $operationId)) {
            return null;
        }

        $pricingUnit = $entry['pricing_unit'] ?? $entry['unit'] ?? null;
        $quantity = (float) ($entry['quantity'] ?? 0);
        $portions = [];
        foreach (($entry['material_quantities'] ?? []) as $materialId => $materialQuantity) {
            $portions[] = ['material_id' => (int) $materialId, 'quantity' => (float) $materialQuantity];
        }
        $covered = array_sum(array_column($portions, 'quantity'));
        if ($portions === [] || $covered + 0.000001 < $quantity) {
            $portions[] = ['material_id' => null, 'quantity' => max(0.0, $quantity - $covered)];
        }

        $total = 0.0;
        $valid = true;
        $issues = [];
        $policyParts = 0;
        $legacyParts = 0;
        $pinnedParts = 0;
        $details = [];

        foreach ($portions as $portion) {
            if ($portion['quantity'] <= 0 && count($portions) > 1) {
                continue;
            }

            $material = $portion['material_id'] ? $this->material($portion['material_id']) : null;
            $resolved = $enabled ? $this->resolve($project, $operationId, $pricingUnit, $material) : null;
            $pin = $pins[$operationId . ':' . (int) ($portion['material_id'] ?? 0)]
                ?? $pins[$operationId . ':0']
                ?? null;

            // 1. Price fixed for the project.
            if ($pin !== null) {
                $pinnedParts++;
                $pinPrice = (float) $pin->price;
                $currentPrice = $resolved['price'] ?? $legacyPrice;
                if (OperationPrice::unitsMismatch($pin->unit, $resolved['unit'] ?? $legacyUnit)) {
                    $currentPrice = null;
                }
                $drift = $currentPrice !== null && $pinPrice > 0 ? ($currentPrice - $pinPrice) / $pinPrice : null;
                $partIssues = $drift !== null && abs($drift) > self::PIN_DRIFT_THRESHOLD ? ['pinned_differs'] : [];
                $issues = array_merge($issues, $partIssues);
                $total += $portion['quantity'] * $pinPrice;
                $details[] = [
                    'material_id' => $portion['material_id'],
                    'material_name' => $material?->name,
                    'quantity' => round($portion['quantity'], 4),
                    'price' => $pinPrice,
                    'unit' => $pin->unit,
                    'method' => $pin->method,
                    'issues' => $partIssues,
                    'legacy' => false,
                    'pinned' => true,
                    'pin_id' => $pin->id,
                    'pin_source' => $pin->source_mode,
                    'pinned_at' => $pin->pinned_at?->toDateTimeString(),
                    'note' => $pin->note,
                    'sample' => $pin->sample_json,
                    'current_price' => $currentPrice,
                    'drift' => $drift !== null ? round($drift, 4) : null,
                ];
                continue;
            }

            // 2. Price base by the project policy.
            if ($resolved !== null) {
                $policyParts++;
                $total += $portion['quantity'] * $resolved['price'];
                $issues = array_merge($issues, $resolved['issues']);
                $details[] = [
                    'material_id' => $portion['material_id'],
                    'material_name' => $material?->name,
                    'quantity' => round($portion['quantity'], 4),
                    'price' => $resolved['price'],
                    'unit' => $resolved['unit'],
                    'method' => $resolved['method'],
                    'issues' => $resolved['issues'],
                    'min' => $resolved['min'],
                    'max' => $resolved['max'],
                    'variation' => $resolved['variation'],
                    'used' => $resolved['used'],
                    'rejected' => $resolved['rejected'],
                    'legacy' => false,
                ];
                continue;
            }

            // 3. Previous pricing.
            $legacyParts++;
            if ($legacyPrice === null) {
                $valid = false;
            } else {
                $total += $portion['quantity'] * $legacyPrice;
            }
            $details[] = [
                'material_id' => $portion['material_id'],
                'material_name' => $material?->name,
                'quantity' => round($portion['quantity'], 4),
                'price' => $legacyPrice,
                'unit' => $legacyUnit,
                'legacy' => true,
            ];
        }

        if ($legacyParts > 0 && $enabled) {
            $issues[] = 'not_backed_by_price_base';
        }

        $kinds = array_filter([
            'pinned' => $pinnedParts,
            'policy' => $policyParts,
            'legacy_fallback' => $legacyParts,
        ]);
        $mode = count($kinds) === 1 ? (string) array_key_first($kinds) : 'mixed';
        if ($mode === 'legacy_fallback' && !$enabled) {
            $mode = 'legacy';
        }
        $costPerUnit = $valid && $quantity > 0 ? round($total / $quantity, 4) : ($valid ? ($details[0]['price'] ?? null) : null);
        $unit = match ($mode) {
            'legacy_fallback', 'legacy' => $legacyUnit,
            'pinned' => $details[0]['unit'] ?? OperationPrice::normalizeUnit($pricingUnit),
            default => OperationPrice::normalizeUnit($pricingUnit),
        };
        // A mixed row can contain incompatible rates even when its display unit is correct.
        $unitMismatch = false;
        foreach ($details as $part) {
            if ($part['price'] !== null && OperationPrice::unitsMismatch($pricingUnit, $part['unit'])) {
                $unitMismatch = true;
                break;
            }
        }
        $valid = $valid && !$unitMismatch;

        return [
            'cost_per_unit' => $unitMismatch && $mode === 'mixed' ? null : $costPerUnit,
            'total' => $valid ? round($total, 2) : null,
            'unit' => $unit,
            'unit_mismatch' => $unitMismatch,
            'is_valid' => $valid,
            'pricing' => [
                'mode' => $mode,
                'method' => $project->operation_price_policy['aggregation'] ?? 'mean',
                'issues' => array_values(array_unique($issues)),
                'parts' => $details,
            ],
        ];
    }

    /**
     * Pinned prices of the project keyed "operation_id:material_key".
     *
     * @return array<string, ProjectOperationPrice>
     */
    public function pinsFor(Project $project): array
    {
        return $this->pinCache[$project->id] ??= ProjectOperationPrice::query()
            ->where('project_id', $project->id)
            ->where('status', ProjectOperationPrice::STATUS_PINNED)
            ->get()
            ->keyBy(fn (ProjectOperationPrice $pin) => $pin->operation_id . ':' . $pin->material_key)
            ->all();
    }

    /**
     * Operations excluded from the project's automatic rows.
     *
     * @return array<int, ProjectOperationPrice> keyed by operation_id
     */
    public function exclusionsFor(Project $project): array
    {
        return $this->exclusionCache[$project->id] ??= ProjectOperationPrice::query()
            ->where('project_id', $project->id)
            ->where('status', ProjectOperationPrice::STATUS_EXCLUDED)
            ->get()
            ->keyBy('operation_id')
            ->all();
    }

    public function forgetProject(Project $project): void
    {
        unset($this->pinCache[$project->id], $this->exclusionCache[$project->id]);
    }

    private function hasPins(array $pins, int $operationId): bool
    {
        foreach (array_keys($pins) as $key) {
            if (str_starts_with($key, $operationId . ':')) {
                return true;
            }
        }

        return false;
    }

    private function material(int $materialId): ?Material
    {
        return array_key_exists($materialId, $this->materialCache)
            ? $this->materialCache[$materialId]
            : ($this->materialCache[$materialId] = Material::query()->find($materialId));
    }

    /**
     * @return Collection<int, OperationPriceObservation>
     */
    private function candidates(Project $project, Operation $operation): Collection
    {
        return $this->candidateCache[$project->user_id . ':' . $operation->id] ??= OperationPriceObservation::query()
            ->with(['operation:id,unit', 'priceListVersion:id,status', 'region:id,name'])
            ->whereIn('operation_id', $this->observations->poolOperationIds($operation))
            ->visibleTo((int) $project->user_id)
            ->get();
    }

    private function evaluate(
        Project $project,
        array $policy,
        OperationPriceObservation $observation,
        ?string $targetUnit,
        ?Material $material,
    ): array {
        $reasons = [];
        $source = $this->sourceOf($project, $observation);

        if (!in_array($source, $policy['sources'], true)) {
            $reasons[] = 'source_not_in_policy';
        }

        // A superseded price list is not a current price, unless the project uses it.
        if ($observation->origin === OperationPriceObservation::ORIGIN_PRICE_LIST
            && $source !== self::SOURCE_PROJECT_PRICE_LISTS
            && $observation->priceListVersion
            && $observation->priceListVersion->status !== PriceListVersion::STATUS_ACTIVE) {
            $reasons[] = 'price_list_inactive';
        }

        $allowUnverified = (bool) ($policy['allow_unverified'] ?? false);
        if (!$observation->is_documented && !$allowUnverified) {
            $reasons[] = 'unverified';
        }

        $valuationDate = CarbonImmutable::parse($project->valuation_date?->toDateString() ?? today()->toDateString());
        $observedAt = $observation->observed_at ? CarbonImmutable::parse($observation->observed_at->toDateString()) : null;
        if ($observedAt && $observedAt->gt($valuationDate)) {
            $reasons[] = 'after_valuation_date';
        } elseif (!$allowUnverified && $observedAt
            && $observedAt->diffInDays($valuationDate) > (int) ($policy['max_observation_age_days'] ?? 90)) {
            $reasons[] = 'too_old';
        }

        $targetRegion = $project->region_id ? (int) $project->region_id : null;
        $candidateRegion = $observation->region_id ? (int) $observation->region_id : null;
        $regionMatch = $targetRegion === null || $candidateRegion === $targetRegion;
        if (($policy['region_strict'] ?? false) && $targetRegion !== null && $candidateRegion !== $targetRegion) {
            $reasons[] = $candidateRegion === null ? 'candidate_region_missing' : 'region_mismatch';
        }

        [$price, $formula, $conversionReason] = $this->convert($observation, $targetUnit, $material);
        if ($conversionReason !== null) {
            $reasons[] = $conversionReason;
        }

        return [
            'id' => (int) $observation->id,
            'source' => $source,
            'organization_name' => $observation->organization_name,
            'source_price' => (float) $observation->source_price,
            'source_unit' => $observation->source_unit,
            'price' => $price,
            'conversion_formula' => $formula,
            'observed_at' => $observation->observed_at?->toDateString(),
            'region' => $observation->region?->name,
            'region_match' => $regionMatch,
            'is_documented' => (bool) $observation->is_documented,
            'source_url' => $observation->source_url,
            'evidence_record_id' => $observation->evidence_record_id,
            'price_list_version_id' => $observation->price_list_version_id,
            'correction_note' => $observation->correction_note,
            'eligible' => $reasons === [],
            'rejection_reasons' => $reasons,
        ];
    }

    /**
     * @return array{0: float|null, 1: string|null, 2: string|null} [price in target unit, formula, rejection reason]
     */
    private function convert(OperationPriceObservation $observation, ?string $targetUnit, ?Material $material): array
    {
        if ($observation->conversion_method === OperationPriceObservation::CONVERSION_SHEET_AREA) {
            [$basePrice, $baseUnit] = [(float) $observation->source_price, 'лист'];
        } elseif ($observation->price_per_unit !== null) {
            [$basePrice, $baseUnit] = [(float) $observation->price_per_unit, OperationPrice::normalizeUnit($observation->operation?->unit)];
        } else {
            return [null, null, 'unit_conversion_missing'];
        }

        if ($targetUnit === null || $baseUnit === $targetUnit) {
            return [round($basePrice, 4), null, null];
        }

        if (in_array($baseUnit, self::SHEET_UNITS, true) && $targetUnit === 'м²') {
            $length = (float) ($material?->length_mm ?? 0);
            $width = (float) ($material?->width_mm ?? 0);
            if ($length <= 0 || $width <= 0) {
                return [null, null, 'sheet_size_missing'];
            }

            $area = ($length * $width) / 1_000_000;

            return [
                round($basePrice / $area, 4),
                sprintf(
                    '%s ₽/лист ÷ %s м² (лист %d×%d мм) = %s ₽/м²',
                    $this->number($basePrice),
                    $this->number($area, 3),
                    (int) $length,
                    (int) $width,
                    $this->number($basePrice / $area),
                ),
                null,
            ];
        }

        return [null, null, 'unit_mismatch'];
    }

    private function sourceOf(Project $project, OperationPriceObservation $observation): string
    {
        if ($observation->price_list_version_id !== null
            && in_array((int) $observation->price_list_version_id, $this->projectVersionIds($project), true)) {
            return self::SOURCE_PROJECT_PRICE_LISTS;
        }

        return (int) $observation->observed_by_user_id === (int) $project->user_id
            ? self::SOURCE_OWN
            : self::SOURCE_SHARED;
    }

    /**
     * @return array<int>
     */
    private function projectVersionIds(Project $project): array
    {
        return $this->projectVersionCache[$project->id] ??= ProjectPriceListVersion::query()
            ->where('project_id', $project->id)
            ->pluck('price_list_version_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Coefficient of variation (population standard deviation / mean).
     *
     * @param array<int, float> $values
     */
    private function variation(array $values): ?float
    {
        $count = count($values);
        if ($count < 2) {
            return null;
        }

        $mean = array_sum($values) / $count;
        if ($mean <= 0) {
            return null;
        }

        $variance = array_sum(array_map(fn (float $v) => ($v - $mean) ** 2, $values)) / $count;

        return sqrt($variance) / $mean;
    }

    private function publicCandidate(array $candidate): array
    {
        unset($candidate['eligible'], $candidate['region_match']);

        return $candidate;
    }

    private function number(float $value, int $decimals = 2): string
    {
        return rtrim(rtrim(number_format($value, $decimals, ',', ' '), '0'), ',');
    }
}
