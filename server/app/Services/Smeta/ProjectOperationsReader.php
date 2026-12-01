<?php

namespace App\Services\Smeta;

use App\Models\Operation;
use App\Models\OperationPrice;
use App\Models\Project;
use App\Models\ProjectPosition;
use App\Services\OperationPricingSummaryService;
use App\Services\OperationPolicyPriceResolver;
use Illuminate\Support\Collection;

final class ProjectOperationsReader
{
    public function __construct(
        protected OperationApplicationResolver $operationApplicationResolver,
        protected OperationPricingSummaryService $operationPricingSummaryService,
        protected OperationPolicyPriceResolver $operationPolicyPriceResolver
    ) {}

    public function read(Project $project): array
    {
        $positions = $project->positions()->with(['material', 'edgeMaterial', 'detailType'])->get();
        $operationsMap = [];
        $applicationRules = $this->operationApplicationResolver->loadRulesForProject($project);
        $applicationRuleRows = $this->resolveApplicationRows($project, $positions, $applicationRules);
        $ruleGroupsByPosition = $this->operationApplicationResolver->exclusionGroupsByPosition($applicationRuleRows);
        // Operations excluded by the user from this project (automatic rows only).
        $excludedOperations = $this->operationPolicyPriceResolver->exclusionsFor($project);

        foreach ($positions as $position) {
            if (!$position->detail_type_id || !$position->detailType) {
                continue;
            }

            $detailType = $position->detailType;
            foreach ($this->resolveDetailTypeOperationRows($detailType) as $dto) {
                $operation = $dto->operation;
                if (!$operation) {
                    continue;
                }

                if (isset($excludedOperations[$operation->id])) {
                    continue;
                }

                // A rule of the same exclusion group already applied to this position.
                if ($this->operationApplicationResolver->isCoveredByRuleGroup($operation, (int) $position->id, $ruleGroupsByPosition)) {
                    continue;
                }

                $quantity = $this->evaluateFormula($dto->quantity_formula ?? '1', $position) * ($position->quantity ?? 1);
                $key = 'detail_type_' . $operation->id;

                if (!isset($operationsMap[$key])) {
                    $operationsMap[$key] = [
                        'operation_id' => $operation->id,
                        'name' => $operation->name ?? '',
                        'category' => $operation->category ?? '',
                        'unit' => $operation->unit ?? 'шт',
                        'quantity' => 0.0,
                        'source' => 'detail_type',
                        'is_manual' => false,
                        'updated_at' => $operation->updated_at?->toDateTimeString(),
                        'source_url' => $operation->origin === 'user' ? null : 'system',
                    ];
                }

                $operationsMap[$key]['quantity'] += $quantity;
            }
        }

        foreach ($applicationRuleRows as $row) {
            $operation = $row['operation'];
            if (isset($excludedOperations[$operation->id])) {
                continue;
            }
            $key = 'application_rule_' . $row['rule_id'] . '_' . $operation->id;

            if (!isset($operationsMap[$key])) {
                $operationsMap[$key] = [
                    'operation_id' => $operation->id,
                    'name' => $operation->name ?? '',
                    'category' => $operation->category ?? '',
                    'unit' => $row['pricing_unit'] ?? ($operation->unit ?? 'м²'),
                    'quantity' => 0.0,
                    'source' => 'auto',
                    'is_manual' => false,
                    'updated_at' => $operation->updated_at?->toDateTimeString(),
                    'source_url' => $operation->origin === 'user' ? null : 'system',
                    'application_rule_id' => $row['rule_id'],
                    'quantity_source' => $row['quantity_source'],
                    'pricing_unit' => $row['pricing_unit'],
                    'tariff_binding_type' => $row['tariff_binding_type'],
                    'tariff_operation_id' => $row['tariff_operation_id'] ?? $operation->id,
                    'context' => $row['context'] ?? [],
                ];
            }

            $operationsMap[$key]['quantity'] += $row['quantity'];

            // Quantity per material: a per-sheet price depends on the material sheet size.
            $rowMaterialId = (int) ($row['context']['material_id'] ?? 0);
            if ($rowMaterialId > 0) {
                $operationsMap[$key]['material_quantities'][$rowMaterialId] =
                    ($operationsMap[$key]['material_quantities'][$rowMaterialId] ?? 0) + $row['quantity'];
            }
        }

        $manualOperations = $project->manualOperations()
            ->with('operation')
            ->get();

        foreach ($manualOperations as $manualOp) {
            $operation = $manualOp->operation;
            if (!$operation) {
                continue;
            }

            $quantity = (float) ($manualOp->quantity ?? 0);

            $key = 'manual_' . $manualOp->id;
            if (!isset($operationsMap[$key])) {
                $operationsMap[$key] = [
                    'id' => $manualOp->id,
                    'key' => $key,
                    'project_manual_operation_id' => $manualOp->id,
                    'operation_id' => $operation->id,
                    'name' => $operation->name ?? '',
                    'category' => $operation->category ?? '',
                    'unit' => $operation->unit ?? 'шт',
                    'quantity' => $quantity,
                    'note' => $manualOp->note,
                    'type' => 'manual',
                    'source' => 'manual',
                    'is_manual' => true,
                    'updated_at' => $operation->updated_at?->toDateTimeString(),
                    'source_url' => $operation->origin === 'user' ? null : 'system',
                ];
            } else {
                $operationsMap[$key]['quantity'] += $quantity;
            }
        }

        $operationIds = array_values(array_unique(array_map(
            fn (array $entry) => (int) ($entry['tariff_operation_id'] ?? $entry['operation_id']),
            $operationsMap
        )));
        $pricingSummaries = $this->operationPricingSummaryService->getSummariesForOperations($operationIds, $project);

        $result = [];
        foreach ($operationsMap as $entry) {
            $tariffOperationId = (int) ($entry['tariff_operation_id'] ?? $entry['operation_id']);
            $pricingSummary = $pricingSummaries[$tariffOperationId] ?? null;
            $effectivePrice = $pricingSummary['effective_price'] ?? null;
            $effectiveSource = $pricingSummary['effective_source'] ?? null;
            $pricingUnit = $entry['pricing_unit'] ?? $entry['unit'] ?? null;
            $resolvedPriceUnit = $effectiveSource['unit'] ?? null;
            $unitMismatch = $this->hasUnitMismatch($pricingUnit, $resolvedPriceUnit);
            $isValid = $effectivePrice !== null && !$unitMismatch;
            $price = $effectivePrice !== null ? (float) $effectivePrice : 0.0;
            $amount = $isValid ? round($entry['quantity'] * $price, 2) : null;
            $pricing = null;

            // Project operation price policy: price from the price base, previous pricing as fallback.
            $policyPrice = $this->operationPolicyPriceResolver->priceEntry(
                $project,
                $entry,
                $effectivePrice !== null ? (float) $effectivePrice : null,
                $resolvedPriceUnit,
            );
            if ($policyPrice !== null) {
                $pricing = $policyPrice['pricing'];
                $resolvedPriceUnit = $policyPrice['unit'];
                $unitMismatch = $pricing['mode'] !== 'policy' && $unitMismatch;
                $price = (float) ($policyPrice['cost_per_unit'] ?? 0.0);
                $effectivePrice = $policyPrice['cost_per_unit'];
                $isValid = $policyPrice['is_valid'] && !$unitMismatch;
                $amount = $isValid ? $policyPrice['total'] : null;
            }
            $mode = ($entry['source'] ?? null) === 'auto' ? 'automatic' : 'manual';

            $result[] = array_merge($entry, [
                'mode' => $mode,
                'price' => $price,
                'effective_price' => $effectivePrice !== null ? (float) $effectivePrice : null,
                'effective_source' => $effectiveSource,
                'cost_per_unit' => $price,
                'pricing_unit' => $pricingUnit,
                'resolved_price_unit' => $resolvedPriceUnit,
                'unit_mismatch' => $unitMismatch,
                'is_valid' => $isValid,
                'amount' => $amount,
                'total_cost' => $amount,
                'pricing' => $pricing,
            ]);
        }

        return $result;
    }

    private function evaluateFormula(?string $formula, ProjectPosition $position): float
    {
        if (!$formula) {
            return 1.0;
        }

        try {
            if (is_numeric($formula)) {
                return (float) $formula;
            }

            return match (trim($formula)) {
                'perimeter_m' => (($position->width + $position->length) * 2) / 1000.0,
                'area_m2' => (($position->width ?? 0) * ($position->length ?? 0)) / 1_000_000.0,
                default => 1.0,
            };
        } catch (\Exception) {
            return 1.0;
        }
    }

    private function resolveDetailTypeOperationRows($detailType): array
    {
        $rows = $detailType->detailTypeOperations()
            ->with('operation')
            ->get()
            ->filter(fn ($row) => $row->operation !== null)
            ->values()
            ->all();

        if (!empty($rows)) {
            return $rows;
        }

        $components = is_array($detailType->components) ? $detailType->components : [];
        if (empty($components)) {
            return [];
        }

        $operationIds = array_values(array_unique(array_filter(array_map(
            fn ($component) => (int) ($component['operation_id'] ?? $component['id'] ?? 0),
            $components
        ))));
        if (empty($operationIds)) {
            return [];
        }

        $operations = Operation::whereIn('id', $operationIds)->get()->keyBy('id');
        $fallbackRows = [];
        $seen = [];

        foreach ($components as $component) {
            $operationId = (int) ($component['operation_id'] ?? $component['id'] ?? 0);
            if ($operationId <= 0 || isset($seen[$operationId]) || !isset($operations[$operationId])) {
                continue;
            }

            $seen[$operationId] = true;
            $fallbackRows[] = (object) [
                'operation' => $operations[$operationId],
                'quantity_formula' => (string) ($component['quantity'] ?? '1'),
            ];
        }

        return $fallbackRows;
    }

    private function resolveApplicationRows(Project $project, Collection $positions, Collection $rules): array
    {
        if ($rules->isEmpty()) {
            return [];
        }

        $rows = $this->operationApplicationResolver->resolve($project, $positions, $rules);

        return array_values(array_filter(array_map(function (array $row) use ($rules) {
            $rule = $rules->firstWhere('id', $row['rule_id']);
            $operation = $rule?->operation;

            if (!$operation) {
                return null;
            }

            return [
                ...$row,
                'operation' => $operation,
            ];
        }, $rows)));
    }

    private function hasUnitMismatch(?string $pricingUnit, ?string $resolvedPriceUnit): bool
    {
        $expectedUnit = OperationPrice::normalizeUnit($pricingUnit);
        $actualUnit = OperationPrice::normalizeUnit($resolvedPriceUnit);

        return $expectedUnit !== null
            && $actualUnit !== null
            && $expectedUnit !== $actualUnit;
    }
}
