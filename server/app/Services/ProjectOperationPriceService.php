<?php

namespace App\Services;

use App\Models\Operation;
use App\Models\Project;
use App\Models\ProjectOperationPrice;
use App\Models\User;
use App\Services\Smeta\ProjectOperationsReader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Operation prices fixed for a project and operations excluded from it.
 *
 * Pinning takes the price the estimate currently uses (price base by the project
 * policy, or the previous pricing) together with a snapshot of its justification,
 * so later changes in the price base no longer move the estimate.
 */
class ProjectOperationPriceService
{
    public function __construct(
        private readonly OperationAccessService $access,
    ) {}

    /**
     * @return array{pins: Collection<int, ProjectOperationPrice>, exclusions: Collection<int, ProjectOperationPrice>}
     */
    public function listForProject(Project $project): array
    {
        $rows = ProjectOperationPrice::query()
            ->with(['operation:id,name,unit', 'pinner:id,name'])
            ->where('project_id', $project->id)
            ->orderBy('operation_id')
            ->orderBy('material_key')
            ->get();

        return [
            'pins' => $rows->where('status', ProjectOperationPrice::STATUS_PINNED)->values(),
            'exclusions' => $rows->where('status', ProjectOperationPrice::STATUS_EXCLUDED)->values(),
        ];
    }

    /**
     * Pin every current operation price of the project that is not pinned yet.
     *
     * @return int number of created pins
     */
    public function pinCurrent(Project $project, User $actor): int
    {
        return DB::transaction(function () use ($project, $actor) {
            $existing = $this->existingKeys($project);
            $created = 0;

            foreach ($this->currentParts($project) as $part) {
                $key = $part['operation_id'] . ':' . $part['material_key'];
                if (isset($existing[$key])) {
                    continue;
                }

                $this->storePin($project, $actor, $part);
                $existing[$key] = true;
                $created++;
            }

            return $created;
        });
    }

    /**
     * Pin one operation: a manual price for the project (note required) or its current price.
     *
     * @param array{material_id?: int|null, price?: float|int|string|null, unit?: string|null, note?: string|null} $input
     * @return Collection<int, ProjectOperationPrice>
     */
    public function pinOperation(Project $project, User $actor, Operation $operation, array $input): Collection
    {
        $this->access->ensureReadable($operation, (int) $project->user_id);
        $materialKey = (int) ($input['material_id'] ?? 0);

        return DB::transaction(function () use ($project, $actor, $operation, $input, $materialKey) {
            if (isset($input['price']) && $input['price'] !== null && $input['price'] !== '') {
                if (trim((string) ($input['note'] ?? '')) === '') {
                    throw ValidationException::withMessages([
                        'note' => ['Укажите обоснование цены для проекта.'],
                    ]);
                }

                return collect([$this->storePin($project, $actor, [
                    'operation_id' => $operation->id,
                    'material_key' => $materialKey,
                    'price' => (float) $input['price'],
                    'unit' => $input['unit'] ?? $operation->unit,
                    'source_mode' => ProjectOperationPrice::SOURCE_MANUAL,
                    'method' => 'manual',
                    'sample' => null,
                    'note' => trim((string) $input['note']),
                ])]);
            }

            $parts = array_values(array_filter(
                $this->currentParts($project),
                fn (array $part) => $part['operation_id'] === (int) $operation->id
                    && ($materialKey === 0 || $part['material_key'] === $materialKey),
            ));

            if ($parts === []) {
                throw ValidationException::withMessages([
                    'operation' => ['У операции в этом проекте нет текущей цены, которую можно закрепить.'],
                ]);
            }

            return collect($parts)->map(fn (array $part) => $this->storePin($project, $actor, [
                ...$part,
                'note' => $input['note'] ?? null,
            ]));
        });
    }

    public function unpin(Project $project, Operation $operation, ?int $materialId = null): int
    {
        return ProjectOperationPrice::query()
            ->where('project_id', $project->id)
            ->where('operation_id', $operation->id)
            ->where('status', ProjectOperationPrice::STATUS_PINNED)
            ->when($materialId !== null, fn ($query) => $query->where('material_key', $materialId))
            ->delete();
    }

    /**
     * Exclude the operation's automatic rows from the project. A whole-operation pin
     * is replaced by the exclusion (same key); per-material pins are kept.
     */
    public function exclude(Project $project, User $actor, Operation $operation, string $note): ProjectOperationPrice
    {
        $this->access->ensureReadable($operation, (int) $project->user_id);

        return ProjectOperationPrice::query()->updateOrCreate(
            ['project_id' => $project->id, 'operation_id' => $operation->id, 'material_key' => 0],
            [
                'status' => ProjectOperationPrice::STATUS_EXCLUDED,
                'price' => null,
                'unit' => null,
                'source_mode' => null,
                'method' => null,
                'sample_json' => null,
                'note' => $note,
                'pinned_by' => $actor->id,
                'pinned_at' => now(),
            ],
        );
    }

    public function include(Project $project, Operation $operation): int
    {
        return ProjectOperationPrice::query()
            ->where('project_id', $project->id)
            ->where('operation_id', $operation->id)
            ->where('status', ProjectOperationPrice::STATUS_EXCLUDED)
            ->delete();
    }

    /**
     * Current priced parts of the project's operation rows, one per operation and material.
     *
     * @return array<int, array{operation_id:int, material_key:int, price:float, unit:?string, source_mode:string, method:?string, sample:?array}>
     */
    private function currentParts(Project $project): array
    {
        $rows = app(ProjectOperationsReader::class)->read($project->fresh());
        $parts = [];

        foreach ($rows as $row) {
            $operationId = (int) ($row['tariff_operation_id'] ?? $row['operation_id'] ?? 0);
            if ($operationId <= 0) {
                continue;
            }

            $pricing = $row['pricing'] ?? null;
            if (!is_array($pricing)) {
                if (($row['effective_price'] ?? null) === null) {
                    continue;
                }
                $parts[$operationId . ':0'] ??= [
                    'operation_id' => $operationId,
                    'material_key' => 0,
                    'price' => (float) $row['effective_price'],
                    'unit' => $row['resolved_price_unit'] ?? $row['pricing_unit'] ?? $row['unit'] ?? null,
                    'source_mode' => ProjectOperationPrice::SOURCE_LEGACY,
                    'method' => null,
                    'sample' => ['effective_source' => $row['effective_source'] ?? null],
                ];
                continue;
            }

            foreach ($pricing['parts'] ?? [] as $part) {
                if (!empty($part['pinned']) || ($part['price'] ?? null) === null) {
                    continue;
                }

                $materialKey = (int) ($part['material_id'] ?? 0);
                $parts[$operationId . ':' . $materialKey] ??= [
                    'operation_id' => $operationId,
                    'material_key' => $materialKey,
                    'price' => (float) $part['price'],
                    'unit' => $part['unit'] ?? null,
                    'source_mode' => !empty($part['legacy'])
                        ? ProjectOperationPrice::SOURCE_LEGACY
                        : ProjectOperationPrice::SOURCE_POLICY,
                    'method' => $part['method'] ?? null,
                    'sample' => array_intersect_key($part, array_flip([
                        'material_name', 'method', 'issues', 'min', 'max', 'variation', 'used', 'rejected',
                    ])) ?: null,
                ];
            }
        }

        return array_values($parts);
    }

    /**
     * @return array<string, true>
     */
    private function existingKeys(Project $project): array
    {
        return ProjectOperationPrice::query()
            ->where('project_id', $project->id)
            ->get(['operation_id', 'material_key'])
            ->mapWithKeys(fn (ProjectOperationPrice $row) => [$row->operation_id . ':' . $row->material_key => true])
            ->all();
    }

    private function storePin(Project $project, User $actor, array $part): ProjectOperationPrice
    {
        return ProjectOperationPrice::query()->updateOrCreate(
            [
                'project_id' => $project->id,
                'operation_id' => $part['operation_id'],
                'material_key' => $part['material_key'],
            ],
            [
                'status' => ProjectOperationPrice::STATUS_PINNED,
                'price' => $part['price'],
                'unit' => $part['unit'],
                'source_mode' => $part['source_mode'],
                'method' => $part['method'],
                'sample_json' => $part['sample'],
                'note' => $part['note'] ?? null,
                'pinned_by' => $actor->id,
                'pinned_at' => now(),
            ],
        );
    }
}
