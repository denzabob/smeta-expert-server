<?php

namespace App\Services;

use App\Exceptions\UnitConversionMissingException;
use App\Models\Material;
use App\Models\MaterialPrice;
use App\Models\MaterialPriceHistory;
use App\Models\Project;
use App\Models\ProjectMaterialPrice;
use App\Models\ProjectMaterialPriceChange;
use App\Models\ProjectPosition;
use App\Models\ProjectRevision;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ProjectMaterialPriceService
{
    public function __construct(
        private readonly MaterialPriceResolver $resolver,
        private readonly PriceUnitConversionService $conversion,
        private readonly MaterialPriceIndexation $indexation,
    ) {}

    public function listForProject(Project $project): Collection
    {
        if (!config('smeta.pricing.project_pins_enabled')) {
            return new Collection();
        }

        return $this->pins($project)->orderBy('role')->orderBy('material_id')->get();
    }

    public function previewRefresh(Project $project, User $actor): array
    {
        return array_map(
            fn (array $proposal) => $proposal['preview'],
            $this->refreshProposals($project, $actor),
        );
    }

    public function hasChangesSinceRevision(Project $project): bool
    {
        return $this->revisionAfterRefresh($project)['changed'];
    }

    /** @return array{revision: ?ProjectRevision, changed: bool} */
    public function revisionAfterRefresh(Project $project): array
    {
        $changeId = ProjectMaterialPriceChange::latestIdForProject($project->id);
        if ($changeId === 0) {
            return ['revision' => null, 'changed' => false];
        }

        $revision = $project->revisions()->whereIn('status', ['locked', 'published'])->latest('number')->first();
        $snapshot = $revision ? json_decode($revision->snapshot_json, true) : [];

        return [
            'revision' => $revision,
            'changed' => $revision !== null && $changeId > (int) ($snapshot['last_material_price_change_id'] ?? 0),
        ];
    }

    public function refreshChanges(Project $project, User $actor, array $selections, bool $apply): array
    {
        return DB::transaction(function () use ($project, $actor, $selections, $apply) {
            $project = $this->lockProject($project);
            $proposals = array_column(
                $this->refreshProposals($project, $actor, array_column($selections, 'pin_id')),
                null,
                'pin_id',
            );
            $validated = [];
            foreach ($selections as $selection) {
                $proposal = $proposals[$selection['pin_id']] ?? null;
                abort_if(
                    !$proposal || !$proposal['preview']['token']
                    || !hash_equals($proposal['preview']['token'], $selection['token'])
                    || ($apply && $proposal['preview']['status'] !== 'changed'),
                    409,
                    'Цены или основания изменились. Повторите проверку актуальности.',
                );
                $validated[] = $proposal;
            }

            $now = now();
            foreach ($validated as $proposal) {
                $pin = $proposal['pin'];
                if (!$apply) {
                    $candidate = $proposal['preview']['proposed'];
                    $check = [
                        'checked_at' => $now->toIso8601String(),
                        'price' => $candidate['price_per_calc_unit'],
                        'unit' => $candidate['target_unit'],
                        'price_date' => $candidate['price_date'],
                        'currency' => $candidate['currency'],
                    ];
                    // Legacy MariaDB schemas can auto-update the first TIMESTAMP column.
                    $this->pins($project)->whereKey($pin->id)->update([
                        'last_price_check' => json_encode($check, JSON_THROW_ON_ERROR),
                        'pinned_at' => $pin->getRawOriginal('pinned_at'),
                    ]);
                    continue;
                }

                $before = $pin->toPricingArray();
                $pin->fill($proposal['attributes']);
                $pin->last_price_check = null;
                $pin->pinned_at = $now;
                $pin->save();
                ProjectMaterialPriceChange::create([
                    'project_id' => $project->id,
                    'material_id' => $pin->material_id,
                    'material_name' => $proposal['preview']['name'],
                    'role' => $pin->role,
                    'changed_by' => $actor->id,
                    'before' => $before,
                    'after' => $pin->toPricingArray(),
                    'changed_at' => $now,
                ]);
            }

            return ['processed' => count($validated), 'data' => $this->listForProject($project)->map->toPricingArray()];
        });
    }

    private function refreshProposals(Project $project, User $actor, ?array $pinIds = null): array
    {
        $pins = $this->pins($project)->when($pinIds !== null, fn ($query) => $query->whereIn('id', $pinIds))
            ->orderBy('role')->orderBy('material_id')->get();
        $materials = Material::query()->with('region')->whereIn('id', $pins->pluck('material_id'))->get()->keyBy('id');
        $used = [
            ProjectMaterialPrice::ROLE_PLATE => $this->positionsUsingRole($project, ProjectMaterialPrice::ROLE_PLATE)
                ->distinct()->pluck('material_id')->flip(),
            ProjectMaterialPrice::ROLE_EDGE => $this->positionsUsingRole($project, ProjectMaterialPrice::ROLE_EDGE)
                ->distinct()->pluck('edge_material_id')->flip(),
        ];
        $proposals = [];

        foreach ($pins as $pin) {
            $material = $materials->get($pin->material_id);
            if (!$material || $material->type !== $pin->role || !isset($used[$pin->role][$pin->material_id])
                || Gate::forUser($actor)->denies('viewCatalog', $material)) {
                continue;
            }

            $exclusions = [];
            foreach ($pin->sample_json['sources'] ?? [] as $source) {
                if (($source['exclusion_type'] ?? null) === 'manual') {
                    $exclusions[] = [
                        'source_kind' => $source['source_kind'],
                        'source_id' => $source['source_id'],
                        'note' => $source['exclusion_reason'],
                    ];
                }
            }
            $resolved = $this->resolver->resolve(
                $project, $material, $actor->id, $this->candidateRows($project, $actor, $material, $pin->role), $exclusions,
            );
            $current = $pin->toPricingArray();
            $comparisonCurrent = $this->comparableBasis($current);
            $current['target_unit'] ??= $pin->role === ProjectMaterialPrice::ROLE_PLATE ? 'лист' : 'м';
            $proposed = null;
            $attributes = null;
            $token = null;
            $delta = null;
            $status = 'unavailable';
            if ($resolved && $this->isPositivePrice($resolved->price)) {
                $attributes = $this->attributes($this->storageSource($resolved->candidate), $actor->id);
                $proposed = (new ProjectMaterialPrice([
                    ...$this->identity($project, $pin->role, $pin->material_id), ...$attributes,
                ]))->toPricingArray();
                $comparisonProposed = $this->comparableBasis($proposed);
                $status = $comparisonCurrent === $comparisonProposed ? 'unchanged' : 'changed';
                $token = hash_hmac('sha256', json_encode([
                    $project->id, $actor->id, $pin->id, $pin->getRawOriginal('pinned_at'),
                    $pin->pinned_by, $pin->note,
                    $comparisonCurrent, $comparisonProposed,
                ], JSON_THROW_ON_ERROR), (string) config('app.key'));
                $normalized = $this->conversion->convert($material, $pin->price_per_calc_unit, $current['target_unit']);
                if ($normalized['ok'] && $normalized['price_per_calc_unit'] > 0) {
                    $delta = round(100 * ($resolved->price / $normalized['price_per_calc_unit'] - 1), 2);
                }
                $proposed['price_date'] = $this->refreshPriceDate($proposed);
            }
            $current['price_date'] = $this->refreshPriceDate($current);

            $proposals[] = [
                'pin_id' => $pin->id,
                'pin' => $pin,
                'attributes' => $attributes,
                'preview' => [
                    'pin_id' => $pin->id,
                    'material_id' => $pin->material_id,
                    'role' => $pin->role,
                    'name' => $material->name,
                    'status' => $status,
                    'current' => $current,
                    'proposed' => $proposed,
                    'delta_percent' => $delta,
                    'token' => $token,
                ],
            ];
        }

        return $proposals;
    }

    private function comparableBasis(array $price): array
    {
        unset($price['pinned_by'], $price['pinned_at'], $price['note'], $price['last_price_check'], $price['purchase_rule']);

        return $price;
    }

    private function refreshPriceDate(array $price): ?string
    {
        return $price['price_date'] ?? collect($price['sample_json']['sources'] ?? [])
            ->where('included', true)->max('price_date');
    }

    public function candidates(Project $project, User $actor, string $role, int $materialId): array
    {
        $material = $this->requireProjectMaterial($project, $actor, $role, $materialId);
        return $this->candidateDecision($project, $actor, $material, $role)['data'];
    }

    public function resolution(Project $project, User $actor, string $role, int $materialId): array
    {
        $material = $this->requireProjectMaterial($project, $actor, $role, $materialId);
        return $this->candidateDecision($project, $actor, $material, $role, true);
    }

    /** @return list<string> */
    public function pricingIssues(Project $project, User $actor, Material $material, string $role): array
    {
        $policy = $project->price_policy;
        $minimumSources = max(1, (int) ($policy['min_sources'] ?? 1));
        if (($policy['aggregation'] ?? 'single') === 'single' && $minimumSources <= 1) {
            return [];
        }

        $candidates = $this->candidateRows($project, $actor, $material, $role);
        $evaluated = array_map(
            fn (array $candidate) => $this->resolver->evaluate($project, $material, $actor->id, $candidate),
            $candidates,
        );
        $eligibleCount = count(array_filter($evaluated, fn (array $candidate) => $candidate['automatic_eligible']));
        $issues = $eligibleCount < $minimumSources ? ['insufficient_sources'] : [];
        if (($policy['aggregation'] ?? 'single') !== 'single' && $this->hasUnitConversionIssue($evaluated)) {
            $issues[] = 'unit_conversion_missing';
        }

        return array_values(array_unique($issues));
    }

    public function candidateDecision(Project $project, User $actor, Material $material, string $role, bool $includePinned = false): array
    {
        $sources = $this->candidateRows($project, $actor, $material, $role, $includePinned);
        $evaluated = array_map(
            fn (array $source) => $this->resolver->evaluate($project, $material, $actor->id, $source),
            $sources,
        );
        $policy = $project->price_policy;
        $aggregationMode = ($policy['aggregation'] ?? 'single') !== 'single';
        $resolutionSources = $aggregationMode
            ? array_values(array_filter($sources, fn (array $source) => $source['source_kind'] !== 'pinned'))
            : $sources;
        $resolutionEvaluated = $aggregationMode
            ? array_values(array_filter($evaluated, fn (array $candidate) => $candidate['source_kind'] !== 'pinned'))
            : $evaluated;
        $resolved = $this->resolver->resolve($project, $material, $actor->id, $resolutionSources);
        if ($resolved) {
            $sampleKeys = [];
            foreach ((array) ($resolved->candidate['sample_json']['sources'] ?? []) as $sampleSource) {
                if (!empty($sampleSource['included'])) {
                    $sampleKeys[$this->sourceKey($sampleSource)] = true;
                }
            }
            foreach ($evaluated as &$candidate) {
                $candidate['selected_by_policy'] = $resolved->sourceKind === ProjectMaterialPrice::SOURCE_AGGREGATION
                    ? isset($sampleKeys[$this->sourceKey($candidate)])
                    : ($candidate['source_kind'] === $resolved->sourceKind && $candidate['source_id'] === $resolved->sourceId);
            }
            unset($candidate);
        }

        $eligibleCount = count(array_filter($resolutionEvaluated, fn (array $candidate) => $candidate['automatic_eligible']));
        $pricingIssues = $resolved?->candidate['pricing_issues'] ?? [];
        if (!$resolved && ($aggregationMode || (int) ($policy['min_sources'] ?? 1) > 1)
            && $eligibleCount < (int) ($policy['min_sources'] ?? 1)) {
            $pricingIssues[] = 'insufficient_sources';
        }
        if (!$resolved && $aggregationMode && $this->hasUnitConversionIssue($resolutionEvaluated)) {
            $pricingIssues[] = 'unit_conversion_missing';
        }

        return [
            'data' => array_map(fn (array $candidate) => MaterialPriceIndexation::allows($project, $candidate)
                ? [...$candidate, 'indexable' => true] : $candidate, $evaluated),
            'selected' => $resolved?->toArray(),
            'pricing_issues' => array_values(array_unique($pricingIssues)),
            'valuation_date' => $project->valuation_date?->toDateString() ?? today()->toDateString(),
            'price_policy' => $policy,
            ...(!empty($policy['indexation_enabled']) ? ['index_catalog_url' => config('price_indices.public_url')] : []),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function candidateRows(Project $project, User $actor, Material $material, string $role, bool $includePinned = false): array
    {
        $sources = [];
        if ($this->isPositivePrice($material->price_per_unit)) {
            $sources[] = $this->catalogSource($material);
        }

        if (Gate::forUser($actor)->allows('view', $material)) {
            foreach ($this->observations($material, $actor)->orderByDesc('observed_at')->orderByDesc('id')->get() as $history) {
                $sources[] = $this->observationSource($material, $history);
            }
        }

        foreach ($this->priceListRows($project, $material, $role)->orderByDesc('id')->get() as $row) {
            $sources[] = $this->priceListSource($material, $row);
        }

        if ($includePinned) {
            $pin = $this->pins($project)->where('role', $role)->where('material_id', $material->id)->first();
            if ($pin) {
                $details = $pin->source_details ?? [];
                $sources[] = [
                    'source_kind' => 'pinned',
                    'role' => $role,
                    'source_id' => $pin->id,
                    'source_label' => 'Уже закреплено · ' . ($details['source_label'] ?? $pin->source_kind),
                    'source_url' => $details['source_url'] ?? null,
                    'basis_url' => $details['basis_url'] ?? null,
                    'region_id' => $details['region_id'] ?? $pin->region_id,
                    'region_name' => $details['region_name'] ?? null,
                    'price_date' => $pin->price_date?->toDateString(),
                    'source_price' => $pin->source_price,
                    'price_per_calc_unit' => $pin->price_per_calc_unit,
                    'source_unit' => $pin->source_unit,
                    'conversion_factor' => $pin->conversion_factor,
                    'target_unit' => $details['target_unit'] ?? null,
                    'conversion_formula' => $details['conversion_formula'] ?? null,
                    'normalization_version' => $details['normalization_version'] ?? null,
                    'method' => $pin->method,
                    ...(!empty($details['indexation']) ? ['indexation' => $details['indexation']] : []),
                    'sample_json' => $pin->sample_json,
                    'pricing_issues' => $pin->sample_json['pricing_issues'] ?? [],
                    'currency' => $pin->currency,
                    'selectable' => false,
                ];
            }
        }

        return $sources;
    }

    public function pin(Project $project, User $actor, string $role, int $materialId, array $input): ProjectMaterialPrice
    {
        return DB::transaction(function () use ($project, $actor, $role, $materialId, $input) {
            $this->lockProject($project);
            $material = $this->requireProjectMaterial($project, $actor, $role, $materialId);
            if ($input['source_kind'] !== ProjectMaterialPrice::SOURCE_AGGREGATION && !empty($input['excluded_candidates'])) {
                throw ValidationException::withMessages([
                    'excluded_candidates' => 'Исключать кандидатов можно только при закреплении выборки.',
                ]);
            }
            if ($input['source_kind'] === ProjectMaterialPrice::SOURCE_AGGREGATION) {
                $rows = $this->candidateRows($project, $actor, $material, $role);
                $this->validateExcludedCandidates($rows, $input['excluded_candidates'] ?? []);
                $resolved = $this->resolver->resolve(
                    $project,
                    $material,
                    $actor->id,
                    $rows,
                    $input['excluded_candidates'] ?? [],
                );
                if (!$resolved) {
                    $evaluated = array_map(
                        fn (array $candidate) => $this->resolver->evaluate($project, $material, $actor->id, $candidate),
                        $rows,
                    );
                    if ($this->hasUnitConversionIssue($evaluated, $input['excluded_candidates'] ?? [])) {
                        throw new UnitConversionMissingException('Не хватает параметров пересчёта единицы цены. Укажите коэффициент и комментарий.');
                    }
                    throw ValidationException::withMessages([
                        'source_kind' => 'Нет подходящих источников для расчёта цены. Проверьте фильтры и исключения.',
                    ]);
                }
                $source = $resolved->candidate;
            } else {
                $source = match ($input['source_kind']) {
                ProjectMaterialPrice::SOURCE_CATALOG => $this->catalogSource($material),
                ProjectMaterialPrice::SOURCE_OBSERVATION => $this->selectedObservation($actor, $material, (int) $input['source_id']),
                ProjectMaterialPrice::SOURCE_PRICE_LIST => $this->priceListSource($material, $this->priceListRows($project, $material, $role)->findOrFail($input['source_id'])),
                ProjectMaterialPrice::SOURCE_MANUAL => array_replace(
                    $this->source(
                        $material,
                        ProjectMaterialPrice::SOURCE_MANUAL,
                        'Ручная цена',
                        $input['price'],
                        date: now()->toDateString(),
                        sourceUnit: $input['source_unit'] ?? $material->unit,
                        conversionFactor: $input['conversion_factor'] ?? null,
                    ),
                    ['conversion_factor_is_manual' => isset($input['conversion_factor'])],
                ),
                };
            }

            $candidate = $input['source_kind'] === ProjectMaterialPrice::SOURCE_AGGREGATION
                ? $source
                : $this->resolver->evaluate($project, $material, $actor->id, $source);
            if (in_array('unit_conversion_missing', $candidate['rejection_reasons'], true)) {
                throw new UnitConversionMissingException('Не хватает параметров пересчёта единицы цены. Укажите коэффициент и комментарий к нему.');
            }
            if (isset($input['index_series_url'])) {
                $candidate = $this->indexation->apply($project, $candidate, $input['index_series_url']);
            } elseif ($input['source_kind'] !== ProjectMaterialPrice::SOURCE_MANUAL && !$candidate['eligible']) {
                throw ValidationException::withMessages([
                    'source_id' => $this->rejectionMessage($candidate['rejection_reasons'][0]),
                ]);
            }
            if (isset($input['conversion_factor']) && trim((string) ($input['note'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    'note' => 'Добавьте комментарий к коэффициенту пересчёта.',
                ]);
            }

            $source = $this->storageSource($candidate);

            if (!$this->isPositivePrice($source['price_per_calc_unit'])) {
                throw ValidationException::withMessages(['price' => 'Для закрепления нужна положительная цена.']);
            }

            $pin = $this->pins($project)->firstOrNew($this->identity($project, $role, $materialId));
            $attributes = $this->attributes($source, $actor->id, $input['note'] ?? null);
            unset($attributes['pinned_at']);
            $pin->fill($attributes);
            if (!$pin->exists || $pin->isDirty()) {
                $pin->last_price_check = null;
                $pin->pinned_at = now();
                $pin->save();
            }

            return $pin->refresh();
        });
    }

    public function pinCurrent(Project $project, User $actor): Collection
    {
        return DB::transaction(function () use ($project, $actor) {
            $this->lockProject($project);
            $activePins = $this->listForProject($project)->keyBy(fn (ProjectMaterialPrice $pin) => $pin->role . ':' . $pin->material_id);

            foreach ([ProjectMaterialPrice::ROLE_PLATE => 'material_id', ProjectMaterialPrice::ROLE_EDGE => 'edge_material_id'] as $role => $column) {
                $ids = $this->positionsUsingRole($project, $role)->distinct()->pluck($column)
                    ->reject(fn ($id) => $activePins->has($role . ':' . $id));
                $materials = Material::query()->with('region')->whereKey($ids->all())->where('type', $role)->get();
                foreach ($materials as $material) {
                    $this->pinByPolicyIfAvailable($project, $actor, $role, $material);
                }
            }

            return $this->listForProject($project);
        });
    }

    public function unpin(Project $project, string $role, int $materialId): void
    {
        DB::transaction(function () use ($project, $role, $materialId) {
            $this->lockProject($project);
            $this->pins($project)->where('role', $role)->where('material_id', $materialId)->delete();
        });
    }

    public function setPlatePurchaseRule(Project $project, User $actor, int $materialId, array $input): ProjectMaterialPrice
    {
        return DB::transaction(function () use ($project, $actor, $materialId, $input) {
            $this->lockProject($project);
            $material = $this->requireProjectMaterial($project, $actor, ProjectMaterialPrice::ROLE_PLATE, $materialId);
            $query = $this->pins($project)->where('role', ProjectMaterialPrice::ROLE_PLATE)->where('material_id', $materialId);
            $pin = $query->first();
            if (!$pin) {
                throw ValidationException::withMessages(['mode' => 'Сначала закрепите цену материала.']);
            }
            if (in_array($input['mode'], [ProjectMaterialPrice::PURCHASE_BY_SHEET, ProjectMaterialPrice::PURCHASE_MIN_LOT], true)
                && ((float) $material->length_mm <= 0 || (float) $material->width_mm <= 0)) {
                throw ValidationException::withMessages(['mode' => 'Укажите длину и ширину листа для этого режима закупки.']);
            }

            $rule = $input['mode'] === null ? null : [
                'mode' => $input['mode'],
                'reason' => trim($input['reason']),
                ...($input['mode'] === ProjectMaterialPrice::PURCHASE_MIN_LOT ? ['min_sheets' => (int) $input['min_sheets']] : []),
            ];
            if ($rule !== $pin->purchase_rule) {
                $query->update([
                    'purchase_rule' => $rule === null ? null : json_encode($rule, JSON_THROW_ON_ERROR),
                    'pinned_at' => $pin->getRawOriginal('pinned_at'),
                ]);
            }

            return $pin->refresh();
        });
    }

    public function pinFirstAssignment(ProjectPosition $position, string $role, int $materialId): void
    {
        $project = $position->project;
        $actor = $project?->user;
        if (!$actor) {
            return;
        }

        $column = $role === ProjectMaterialPrice::ROLE_PLATE ? 'material_id' : 'edge_material_id';
        if ($this->positionsUsingRole($project, $role)->where($column, $materialId)->whereKeyNot($position->id)->exists()) {
            return;
        }

        $material = Material::query()->with('region')->where('type', $role)->find($materialId);
        if ($material) {
            $this->pinByPolicyIfAvailable($project, $actor, $role, $material);
        }
    }

    private function pinByPolicyIfAvailable(Project $project, User $actor, string $role, Material $material): void
    {
        if (Gate::forUser($actor)->denies('viewCatalog', $material)) {
            return;
        }

        $resolved = $this->resolver->resolve(
            $project,
            $material,
            $actor->id,
            $this->candidateRows($project, $actor, $material, $role),
        );
        if (!$resolved) {
            return;
        }
        if ($resolved->sourceKind === 'pinned') {
            return;
        }

        $pin = new ProjectMaterialPrice([
            ...$this->identity($project, $role, $material->id),
            ...$this->attributes($this->storageSource($resolved->candidate), $actor->id),
        ]);
        $now = $pin->freshTimestamp();
        $pin->setCreatedAt($now);
        $pin->setUpdatedAt($now);

        // On conflict, keep the previously applied amount, provenance and timestamps.
        $this->pins($project)->toBase()->upsert(
            [$pin->getAttributes()],
            ['project_id', 'material_id', 'role'],
            ['material_id'],
        );
    }

    private function storageSource(array $candidate): array
    {
        return array_diff_key($candidate, array_flip([
            'selection_source', 'policy_priority', 'eligible', 'automatic_eligible',
            'selected_by_policy', 'rejection_reasons', 'automatic_rejection_reasons', 'region_priority',
            'unit_conversion_issue', 'conversion_factor_is_manual', 'pricing_issues',
        ]));
    }

    private function validateExcludedCandidates(array $sources, array $excludedCandidates): void
    {
        $known = array_fill_keys(array_map(fn (array $source) => $this->sourceKey($source), $sources), true);
        $seen = [];

        foreach ($excludedCandidates as $index => $exclusion) {
            if (trim((string) ($exclusion['note'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    "excluded_candidates.{$index}.note" => 'Укажите причину исключения источника.',
                ]);
            }

            $key = $this->sourceKey($exclusion);
            if (!isset($known[$key]) || isset($seen[$key])) {
                throw ValidationException::withMessages([
                    "excluded_candidates.{$index}.source_id" => 'Источник не найден или указан повторно. Обновите список оснований.',
                ]);
            }
            $seen[$key] = true;
        }
    }

    private function sourceKey(array $source): string
    {
        return (string) ($source['source_kind'] ?? '') . ':' . (string) ($source['source_id'] ?? '');
    }

    private function hasUnitConversionIssue(array $evaluated, array $excludedCandidates = []): bool
    {
        $excluded = array_fill_keys(array_map(fn (array $candidate) => $this->sourceKey($candidate), $excludedCandidates), true);

        return !empty(array_filter($evaluated, fn (array $candidate) =>
            $candidate['policy_priority'] !== null
            && empty($candidate['manually_excluded'])
            && !isset($excluded[$this->sourceKey($candidate)])
            && in_array('unit_conversion_missing', $candidate['rejection_reasons'], true)
        ));
    }

    private function rejectionMessage(string $reason): string
    {
        return match ($reason) {
            'unit_conversion_missing' => 'Не хватает параметров пересчёта единицы цены.',
            'after_valuation_date' => 'Основание получено после даты оценки проекта.',
            'observation_date_missing' => 'У наблюдения не указана дата.',
            'observation_too_old' => 'Наблюдение старше допустимого срока для проекта.',
            'candidate_region_missing' => 'У основания не указан регион при строгом выборе региона.',
            'region_mismatch' => 'Регион основания не совпадает с регионом проекта.',
            default => 'Основание не подходит для ценовой политики проекта.',
        };
    }

    private function requireProjectMaterial(Project $project, User $actor, string $role, int $materialId): Material
    {
        $column = $role === ProjectMaterialPrice::ROLE_PLATE ? 'material_id' : 'edge_material_id';
        abort_unless($this->positionsUsingRole($project, $role)->where($column, $materialId)->exists(), 404);
        $material = Material::query()->with('region')->where('type', $role)->findOrFail($materialId);
        abort_unless(Gate::forUser($actor)->allows('viewCatalog', $material), 404);

        return $material;
    }

    private function positionsUsingRole(Project $project, string $role): Builder
    {
        return ProjectPosition::query()->where('project_id', $project->id)
            ->where(fn (Builder $query) => $query->whereNull('kind')->orWhere('kind', '!=', ProjectPosition::KIND_FACADE))
            ->when($role === ProjectMaterialPrice::ROLE_EDGE,
                fn (Builder $query) => $query->whereNotNull('edge_material_id')->whereNotIn('edge_scheme', ['', 'none']),
                fn (Builder $query) => $query->whereNotNull('material_id'));
    }

    private function observations(Material $material, User $actor): Builder
    {
        return MaterialPriceHistory::query()->with('region')->where('material_id', $material->id)
            ->visibleTo($actor->id)
            ->where('currency', 'RUB')->where('price_per_unit', '>', 0);
    }

    private function priceListRows(Project $project, Material $material, string $role): Builder
    {
        return MaterialPrice::query()->with(['priceListVersion.priceList.supplier', 'supplier'])
            ->where('material_id', $material->id)->where('currency', 'RUB')
            ->where('conversion_factor', '>', 0)->where('price_per_internal_unit', '>', 0)
            ->where('source_price', '>', 0)
            ->whereIn('price_list_version_id', $project->priceListVersionLinks()->where('role', 'material_price')->select('price_list_version_id'))
            ->whereHas('priceListVersion.priceList.supplier', fn (Builder $query) => $query->where('user_id', $project->user_id))
            ->where(fn (Builder $query) => $query->whereNull('supplier_id')->orWhereHas('supplier',
                fn (Builder $supplier) => $supplier->where('user_id', $project->user_id)));
    }

    private function selectedObservation(User $actor, Material $material, int $id): array
    {
        abort_unless(Gate::forUser($actor)->allows('view', $material), 404);

        return $this->observationSource($material, $this->observations($material, $actor)->findOrFail($id));
    }

    private function catalogSource(Material $material): array
    {
        return $this->source(
            $material, ProjectMaterialPrice::SOURCE_CATALOG, 'Цена каталога', $material->price_per_unit,
            date: $material->price_checked_at?->toDateString(), url: $material->source_url,
            regionId: $material->region_id, regionName: $material->region?->name,
        );
    }

    private function observationSource(Material $material, MaterialPriceHistory $history): array
    {
        return $this->source(
            $material, ProjectMaterialPrice::SOURCE_OBSERVATION,
            ($history->isPrivate() ? 'Личное наблюдение #' : 'Наблюдение #') . $history->id,
            $history->source_price ?? $history->price_per_unit, id: $history->id, date: ($history->observed_at ?? $history->valid_from)?->toDateString(),
            url: $history->source_url, regionId: $history->region_id, regionName: $history->region?->name,
            evidenceId: $history->evidence_record_id,
            sourceUnit: $history->source_unit ?? $material->unit,
            conversionFactor: $history->conversion_factor,
        ) + [
            'observation_visibility' => $history->visibility,
            'observed_by_user_id' => $history->observed_by_user_id,
        ];
    }

    private function priceListSource(Material $material, MaterialPrice $row): array
    {
        $version = $row->priceListVersion;
        $supplier = $row->supplier ?? $version->priceList->supplier;
        $label = $supplier->name . ' · ' . $version->priceList->name . ' · версия ' . $version->version_number;
        $regionId = $version->metadata['region_id']
            ?? $version->priceList->metadata['region_id']
            ?? $supplier->metadata['region_id']
            ?? null;
        $region = $regionId ? \App\Models\Region::find($regionId) : null;

        return $this->source(
            $material, ProjectMaterialPrice::SOURCE_PRICE_LIST, $label, $row->source_price,
            id: $row->id, date: ($version->effective_date ?? $version->captured_at ?? $version->created_at)?->toDateString(),
            url: $version->source_url, regionId: $region?->id, regionName: $region?->name,
            versionId: $version->id, basisUrl: url('/api/price-list-versions/' . $version->id),
            sourceUnit: $row->source_unit ?? $material->unit,
            conversionFactor: $row->conversion_factor,
        );
    }

    private function source(
        Material $material,
        string $kind,
        string $label,
        float|string|null $price,
        ?int $id = null,
        ?string $date = null,
        ?string $url = null,
        ?int $regionId = null,
        ?string $regionName = null,
        ?int $evidenceId = null,
        ?int $versionId = null,
        ?string $basisUrl = null,
        ?string $sourceUnit = null,
        float|string|null $conversionFactor = null,
    ): array {
        $url = trim((string) $url);

        return [
            'source_kind' => $kind,
            'source_id' => $id,
            'source_label' => $label,
            'source_url' => preg_match('~^https?://~i', $url) ? $url : null,
            'basis_url' => $basisUrl,
            'region_id' => $regionId,
            'region_name' => $regionName,
            'price_date' => $date,
            'source_price' => $price,
            'price_per_calc_unit' => $price,
            'source_unit' => $sourceUnit ?: $material->unit,
            'conversion_factor' => $conversionFactor,
            'currency' => 'RUB',
            'material_price_history_id' => $kind === ProjectMaterialPrice::SOURCE_OBSERVATION ? $id : null,
            'material_price_id' => $kind === ProjectMaterialPrice::SOURCE_PRICE_LIST ? $id : null,
            'evidence_record_id' => $evidenceId,
            'price_list_version_id' => $versionId,
        ];
    }

    private function attributes(array $source, int $actorId, ?string $note = null): array
    {
        $sourceDetails = array_diff_key($source, array_flip(['sample_json', 'pricing_issues']));

        return [
            'source_kind' => $source['source_kind'],
            'source_price' => $source['source_price'],
            'source_unit' => $source['source_unit'],
            'conversion_factor' => $source['conversion_factor'],
            'price_per_calc_unit' => $source['price_per_calc_unit'],
            'currency' => $source['currency'],
            'material_price_history_id' => $source['material_price_history_id'],
            'material_price_id' => $source['material_price_id'],
            'evidence_record_id' => $source['evidence_record_id'],
            'region_id' => $source['region_id'],
            'price_date' => $source['price_date'],
            'source_details' => $sourceDetails,
            'method' => $source['method'] ?? 'single',
            'sample_json' => $source['sample_json'] ?? null,
            'pinned_by' => $actorId,
            'pinned_at' => now(),
            'note' => $note,
        ];
    }

    private function identity(Project $project, string $role, int $materialId): array
    {
        return ['project_id' => $project->id, 'role' => $role, 'material_id' => $materialId];
    }

    private function pins(Project $project): Builder
    {
        return ProjectMaterialPrice::query()->where('project_id', $project->id);
    }

    private function lockProject(Project $project): Project
    {
        return Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
    }

    private function isPositivePrice(mixed $price): bool
    {
        return is_numeric($price) && (float) $price >= 0.0001;
    }
}
