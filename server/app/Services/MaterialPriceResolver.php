<?php

namespace App\Services;

use App\Dto\ResolvedMaterialPrice;
use App\Models\Material;
use App\Models\Project;
use App\Models\ProjectMaterialPrice;
use Carbon\CarbonImmutable;

class MaterialPriceResolver
{
    public function __construct(
        private readonly PriceUnitConversionService $unitConversion,
        private readonly PriceAggregationService $aggregation,
    ) {}

    public function evaluate(Project $project, Material $material, int $actorId, array $candidate): array
    {
        $policy = $project->price_policy;
        $source = $this->policySource($candidate, $actorId);
        $priority = array_search($source, $policy['sources'], true);
        $reasons = [];
        $valuationDate = $project->valuation_date?->toDateString() ?? today()->toDateString();
        $priceDate = $candidate['price_date'] ?? null;

        $legacyPinned = $candidate['source_kind'] === 'pinned'
            && ($candidate['normalization_version'] ?? null) !== 'material_unit_v1';
        $indexedPin = $candidate['source_kind'] === 'pinned'
            && ($candidate['method'] ?? null) === ProjectMaterialPrice::METHOD_INDEXED;
        $conversion = ($legacyPinned || $indexedPin)
            ? [
                'ok' => true,
                'source_price' => (float) ($candidate['source_price'] ?? $candidate['price_per_calc_unit'] ?? 0),
                'source_unit' => (string) ($candidate['source_unit'] ?? $material->unit),
                'target_unit' => $candidate['target_unit']
                    ?? (($candidate['role'] ?? null) === ProjectMaterialPrice::ROLE_PLATE ? 'лист' : 'м'),
                'conversion_factor' => (float) ($candidate['conversion_factor'] ?? 1),
                'price_per_calc_unit' => (float) ($candidate['price_per_calc_unit'] ?? 0),
                'conversion_formula' => $candidate['conversion_formula'] ?? null,
                'conversion_method' => 'legacy',
            ]
            : $this->unitConversion->convert(
                $material,
                $candidate['source_price'] ?? $candidate['price_per_calc_unit'] ?? 0,
                $candidate['source_unit'] ?? $material->unit,
                $candidate['conversion_factor'] ?? null,
                (bool) ($candidate['conversion_factor_is_manual'] ?? false),
            );
        if (!$conversion['ok']) {
            $reasons[] = $conversion['reason'];
        }

        if ($priceDate && CarbonImmutable::parse($priceDate)->gt(CarbonImmutable::parse($valuationDate))) {
            $reasons[] = 'after_valuation_date';
        }

        if ($source === 'own_observations' || $source === 'shared_observations') {
            if (!$priceDate) {
                $reasons[] = 'observation_date_missing';
            } elseif (CarbonImmutable::parse($priceDate)->diffInDays(CarbonImmutable::parse($valuationDate)) > $policy['max_observation_age_days']) {
                $reasons[] = 'observation_too_old';
            }
        }

        $targetRegionValue = $project->region_id ?? $material->region_id;
        $candidateRegionValue = $candidate['region_id'] ?? null;
        $targetRegionId = $targetRegionValue === null ? null : (int) $targetRegionValue;
        $candidateRegionId = $candidateRegionValue === null ? null : (int) $candidateRegionValue;
        if ($policy['region_strict'] && $targetRegionId !== null && $targetRegionId !== $candidateRegionId) {
            $reasons[] = $candidateRegionId === null ? 'candidate_region_missing' : 'region_mismatch';
        }

        $regionPriority = $targetRegionId === null || $candidateRegionId === $targetRegionId
            ? 0
            : ($candidateRegionId === null ? 1 : 2);

        return [
            ...$candidate,
            'source_price' => $conversion['source_price'],
            'source_unit' => $conversion['source_unit'],
            'conversion_factor' => $conversion['conversion_factor'] ?? ($candidate['conversion_factor'] ?? null),
            'target_unit' => $conversion['target_unit'],
            'price_per_calc_unit' => $conversion['price_per_calc_unit'] ?? null,
            'conversion_formula' => $conversion['conversion_formula'] ?? null,
            'conversion_method' => $conversion['conversion_method'] ?? null,
            'normalization_version' => $conversion['ok'] && !$legacyPinned ? 'material_unit_v1' : null,
            'unit_conversion_issue' => $conversion['reason'] ?? null,
            'pricing_issues' => array_values(array_unique([
                ...(is_array($candidate['pricing_issues'] ?? null) ? $candidate['pricing_issues'] : []),
                ...($conversion['ok'] ? [] : [$conversion['reason']]),
            ])),
            'selection_source' => $source,
            'policy_priority' => $priority === false ? null : $priority + 1,
            'eligible' => $reasons === [],
            'automatic_eligible' => $reasons === [] && $priority !== false,
            'selected_by_policy' => false,
            'rejection_reasons' => $reasons,
            'automatic_rejection_reasons' => $priority === false ? ['source_not_in_policy'] : [],
            'region_priority' => $regionPriority,
        ];
    }

    /** @param array<int, array<string, mixed>> $candidates */
    public function resolve(
        Project $project,
        Material $material,
        int $actorId,
        array $candidates,
        array $excludedCandidates = [],
    ): ?ResolvedMaterialPrice
    {
        $evaluated = array_map(fn (array $candidate) => $this->evaluate($project, $material, $actorId, $candidate), $candidates);
        $manualExclusions = [];
        foreach ($excludedCandidates as $exclusion) {
            if (!is_array($exclusion) || trim((string) ($exclusion['note'] ?? '')) === '') {
                continue;
            }
            $manualExclusions[$this->candidateKey($exclusion)] = trim((string) $exclusion['note']);
        }

        foreach ($evaluated as &$candidate) {
            $key = $this->candidateKey($candidate);
            if (!array_key_exists($key, $manualExclusions)) {
                continue;
            }
            $candidate['manually_excluded'] = true;
            $candidate['manual_exclusion_reason'] = $manualExclusions[$key];
            $candidate['eligible'] = false;
            $candidate['automatic_eligible'] = false;
            $candidate['rejection_reasons'] = array_values(array_unique([
                ...$candidate['rejection_reasons'], 'manually_excluded',
            ]));
        }
        unset($candidate);

        $eligible = array_values(array_filter($evaluated, fn (array $candidate) => $candidate['automatic_eligible']));
        $policySources = array_flip($project->price_policy['sources']);

        usort($eligible, function (array $left, array $right) use ($policySources): int {
            $priority = $policySources[$left['selection_source']] <=> $policySources[$right['selection_source']];
            if ($priority !== 0) {
                return $priority;
            }

            $region = $left['region_priority'] <=> $right['region_priority'];
            if ($region !== 0) {
                return $region;
            }

            $date = strcmp((string) ($right['price_date'] ?? ''), (string) ($left['price_date'] ?? ''));
            return $date !== 0 ? $date : ((int) ($right['source_id'] ?? 0) <=> (int) ($left['source_id'] ?? 0));
        });

        if ($eligible === []) {
            return null;
        }

        $method = $project->price_policy['aggregation'] ?? 'single';
        $minimumSources = max(1, (int) ($project->price_policy['min_sources'] ?? 1));
        $issues = count($eligible) < $minimumSources ? ['insufficient_sources'] : [];
        if ($method !== 'single' && !empty(array_filter($evaluated, fn (array $candidate) =>
            $candidate['policy_priority'] !== null
            && empty($candidate['manually_excluded'])
            && in_array('unit_conversion_missing', $candidate['rejection_reasons'], true)
        ))) {
            $issues[] = 'unit_conversion_missing';
        }
        $selected = $eligible[0];
        $selected['selected_by_policy'] = true;

        if ($method === 'single') {
            $selected['method'] = ($selected['method'] ?? null) === ProjectMaterialPrice::METHOD_INDEXED
                ? ProjectMaterialPrice::METHOD_INDEXED : 'single';
            $selected['pricing_issues'] = array_values(array_unique([
                ...($selected['pricing_issues'] ?? []), ...$issues,
            ]));
            if ($issues !== []) {
                $selected['sample_json'] = $this->sample(
                    $evaluated,
                    [$this->candidateKey($selected)],
                    'single',
                    $minimumSources,
                    $issues,
                );
            }
            $aggregatedPrice = (float) $selected['price_per_calc_unit'];
            $candidate = $selected;
        } else {
            $aggregate = $this->aggregation->aggregate(
                array_map(fn (array $candidate) => (float) $candidate['price_per_calc_unit'], $eligible),
                $method,
                precision: 4,
            );
            $includedKeys = array_map(fn (array $candidate) => $this->candidateKey($candidate), $eligible);
            $sample = $this->sample($evaluated, $includedKeys, $method, $minimumSources, $issues);
            $aggregatedPrice = (float) $aggregate['aggregated'];
            $candidate = [
                'source_kind' => ProjectMaterialPrice::SOURCE_AGGREGATION,
                'source_id' => null,
                'source_label' => $this->aggregationLabel($method, count($eligible)),
                'source_url' => null,
                'basis_url' => null,
                'region_id' => null,
                'region_name' => null,
                'price_date' => null,
                'source_price' => $aggregatedPrice,
                'price_per_calc_unit' => $aggregatedPrice,
                'source_unit' => $selected['target_unit'],
                'target_unit' => $selected['target_unit'],
                'conversion_factor' => 1,
                'conversion_formula' => null,
                'conversion_method' => 'aggregation',
                'normalization_version' => 'material_unit_v1',
                'currency' => 'RUB',
                'material_price_history_id' => null,
                'material_price_id' => null,
                'evidence_record_id' => null,
                'price_list_version_id' => null,
                'method' => $method,
                'sample_json' => $sample,
                'pricing_issues' => $issues,
                'selection_source' => 'aggregation',
                'policy_priority' => null,
                'eligible' => true,
                'automatic_eligible' => true,
                'selected_by_policy' => true,
                'rejection_reasons' => [],
                'automatic_rejection_reasons' => [],
                'region_priority' => 0,
            ];
        }

        $rejected = array_values(array_filter($evaluated, fn (array $candidate) => !$candidate['automatic_eligible']));

        return new ResolvedMaterialPrice(
            price: $aggregatedPrice,
            unit: (string) $candidate['target_unit'],
            conversionFactor: (float) ($candidate['conversion_factor'] ?? 1),
            sourceKind: (string) $candidate['source_kind'],
            sourceId: isset($candidate['source_id']) ? (int) $candidate['source_id'] : null,
            basisUrl: $candidate['basis_url'] ?? $candidate['source_url'] ?? null,
            priceDate: $candidate['price_date'] ?? null,
            regionId: isset($candidate['region_id']) ? (int) $candidate['region_id'] : null,
            rejectedCandidates: $rejected,
            candidate: $candidate,
        );
    }

    private function sample(array $evaluated, array $includedKeys, string $method, int $minimumSources, array $issues): array
    {
        return [
            'method' => $method,
            'min_sources' => $minimumSources,
            'source_count' => count($includedKeys),
            'candidate_count' => count($evaluated),
            'pricing_issues' => $issues,
            'sources' => array_map(function (array $candidate) use ($includedKeys, $method): array {
                $key = $this->candidateKey($candidate);
                $included = in_array($key, $includedKeys, true);
                $reasons = array_values(array_unique([
                    ...($candidate['rejection_reasons'] ?? []),
                    ...($candidate['automatic_rejection_reasons'] ?? []),
                ]));

                return [
                    'source_kind' => $candidate['source_kind'],
                    'source_id' => $candidate['source_id'] ?? null,
                    'source_label' => $candidate['source_label'] ?? $candidate['source_kind'],
                    'source_url' => $candidate['source_url'] ?? null,
                    'basis_url' => $candidate['basis_url'] ?? null,
                    'source_price' => $candidate['source_price'] ?? null,
                    'source_unit' => $candidate['source_unit'] ?? null,
                    'conversion_factor' => $candidate['conversion_factor'] ?? null,
                    'price_per_calc_unit' => $candidate['price_per_calc_unit'] ?? null,
                    'target_unit' => $candidate['target_unit'] ?? null,
                    'conversion_formula' => $candidate['conversion_formula'] ?? null,
                    'price_date' => $candidate['price_date'] ?? null,
                    'region_id' => $candidate['region_id'] ?? null,
                    'region_name' => $candidate['region_name'] ?? null,
                    'included' => $included,
                    'exclusion_type' => $included ? null : (!empty($candidate['manually_excluded']) ? 'manual' : ($reasons !== [] ? 'policy' : ($method === 'single' ? 'single' : 'policy'))),
                    'exclusion_reason' => $candidate['manual_exclusion_reason'] ?? null,
                    'rejection_reasons' => $reasons,
                    'observation_visibility' => $candidate['observation_visibility'] ?? null,
                ];
            }, $evaluated),
        ];
    }

    private function candidateKey(array $candidate): string
    {
        return (string) ($candidate['source_kind'] ?? '') . ':' . (string) ($candidate['source_id'] ?? '');
    }

    private function aggregationLabel(string $method, int $count): string
    {
        $label = match ($method) {
            'median' => 'Медиана',
            'min' => 'Минимум',
            'mean' => 'Среднее',
            default => 'Агрегация',
        };

        return $label . ' по ' . $count . ' источникам';
    }

    private function policySource(array $candidate, int $actorId): string
    {
        if ($candidate['source_kind'] === 'pinned') {
            return 'pinned';
        }

        if ($candidate['source_kind'] === 'price_list_row') {
            return 'project_price_lists';
        }

        if ($candidate['source_kind'] === 'observation') {
            return (int) ($candidate['observed_by_user_id'] ?? 0) === $actorId
                ? 'own_observations'
                : 'shared_observations';
        }

        return $candidate['source_kind'];
    }
}
