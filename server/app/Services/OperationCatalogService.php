<?php

namespace App\Services;

use App\Models\Operation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Shared operation catalog.
 *
 * Catalog entries are public (published by a user) or curated (checked by an admin)
 * operations. Other users never use a catalog entry directly: they link their own
 * operation to it (catalog_operation_id) or adopt a linked copy. Rules, projects and
 * prices of a user therefore never depend on another user's operation row, and
 * merging duplicates only moves links.
 */
class OperationCatalogService
{
    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function list(int $userId, ?string $search = null, ?string $kind = null, int $limit = 50): Collection
    {
        $query = Operation::query()
            ->inCatalog()
            ->withCount('linkedOperations as linked_count')
            ->orderByRaw("CASE WHEN visibility = ? THEN 0 ELSE 1 END", [Operation::VISIBILITY_CURATED])
            ->orderBy('name')
            ->limit(max(1, min($limit, 200)));

        if ($kind) {
            $query->where('operation_kind', $kind);
        }

        $tokens = array_values(array_filter(preg_split('/\s+/u', Operation::normalizeSearchName((string) $search)) ?: []));
        foreach ($tokens as $token) {
            $query->where('search_name', 'like', '%' . $token . '%');
        }

        $operations = $query->get();

        $myLinks = Operation::query()
            ->where('user_id', $userId)
            ->whereIn('catalog_operation_id', $operations->pluck('id'))
            ->pluck('id', 'catalog_operation_id');

        return $operations->map(fn (Operation $operation) => [
            'id' => $operation->id,
            'name' => $operation->name,
            'category' => $operation->category,
            'unit' => $operation->unit,
            'operation_kind' => $operation->operation_kind,
            'description' => $operation->description,
            'visibility' => $operation->visibility,
            'linked_count' => (int) $operation->linked_count,
            'is_own' => $operation->user_id !== null && (int) $operation->user_id === $userId,
            'my_operation_id' => $myLinks->get($operation->id),
        ])->values();
    }

    public function publish(Operation $operation, int $userId): Operation
    {
        $this->ensureOwner($operation, $userId);

        if ($operation->catalog_operation_id !== null) {
            throw ValidationException::withMessages([
                'operation' => ['Операция связана с каталогом. Сначала отвяжите её, чтобы опубликовать отдельно.'],
            ]);
        }

        if ($operation->visibility === Operation::VISIBILITY_PRIVATE) {
            $operation->forceFill(['visibility' => Operation::VISIBILITY_PUBLIC])->save();
        }

        return $operation->fresh();
    }

    public function unpublish(Operation $operation, int $userId): Operation
    {
        $this->ensureOwner($operation, $userId);

        if ($operation->foreignLinksCount() > 0) {
            throw ValidationException::withMessages([
                'operation' => ['Операцию уже используют другие пользователи, снять её с публикации нельзя.'],
            ]);
        }

        $operation->forceFill(['visibility' => Operation::VISIBILITY_PRIVATE])->save();

        return $operation->fresh();
    }

    public function link(Operation $operation, int $catalogOperationId, int $userId): Operation
    {
        $this->ensureOwner($operation, $userId);

        if ($operation->isInCatalog()) {
            throw ValidationException::withMessages([
                'operation' => ['Опубликованную операцию нельзя связать с другой. Сначала снимите её с публикации.'],
            ]);
        }

        $target = Operation::query()->inCatalog()->find($catalogOperationId);

        if (!$target || (int) $target->id === (int) $operation->id) {
            throw ValidationException::withMessages([
                'catalog_operation_id' => ['Операция каталога не найдена.'],
            ]);
        }

        if ($target->operation_kind !== $operation->operation_kind) {
            throw ValidationException::withMessages([
                'catalog_operation_id' => ['Вид операции каталога не совпадает с вашей операцией.'],
            ]);
        }

        $operation->forceFill(['catalog_operation_id' => $target->id])->save();

        return $operation->fresh(['catalogOperation']);
    }

    public function unlink(Operation $operation, int $userId): Operation
    {
        $this->ensureOwner($operation, $userId);

        $operation->forceFill(['catalog_operation_id' => null])->save();

        return $operation->fresh();
    }

    public function setCurated(Operation $operation, bool $curated): Operation
    {
        if (!$operation->isInCatalog() || $operation->catalog_operation_id !== null) {
            throw ValidationException::withMessages([
                'operation' => ['Операция не опубликована в каталоге.'],
            ]);
        }

        if (!$curated && $operation->user_id === null) {
            throw ValidationException::withMessages([
                'operation' => ['Системная операция всегда проверенная.'],
            ]);
        }

        $operation->forceFill([
            'visibility' => $curated ? Operation::VISIBILITY_CURATED : Operation::VISIBILITY_PUBLIC,
        ])->save();

        return $operation->fresh();
    }

    /**
     * Merge a duplicate catalog entry into another one: every link to the source moves
     * to the target, and the source becomes its owner's private operation linked to the
     * target. Nothing else of any user changes.
     *
     * @return array{moved_links:int, source:Operation, target:Operation}
     */
    public function merge(Operation $source, Operation $target): array
    {
        if ((int) $source->id === (int) $target->id) {
            throw ValidationException::withMessages(['target_id' => ['Нельзя объединить операцию саму с собой.']]);
        }

        foreach ([$source, $target] as $operation) {
            if (!$operation->isInCatalog() || $operation->catalog_operation_id !== null) {
                throw ValidationException::withMessages([
                    'target_id' => ['Обе операции должны быть записями каталога.'],
                ]);
            }
        }

        if ($source->user_id === null) {
            throw ValidationException::withMessages([
                'operation' => ['Системную операцию нельзя объединить с другой.'],
            ]);
        }

        if ($source->operation_kind !== $target->operation_kind) {
            throw ValidationException::withMessages([
                'target_id' => ['Вид операций не совпадает.'],
            ]);
        }

        return DB::transaction(function () use ($source, $target) {
            $moved = Operation::query()
                ->where('catalog_operation_id', $source->id)
                ->update(['catalog_operation_id' => $target->id]);

            $source->forceFill([
                'visibility' => Operation::VISIBILITY_PRIVATE,
                'catalog_operation_id' => $target->id,
            ])->save();

            return [
                'moved_links' => $moved,
                'source' => $source->fresh(),
                'target' => $target->fresh(),
            ];
        });
    }

    private function ensureOwner(Operation $operation, int $userId): void
    {
        if ($operation->user_id === null || (int) $operation->user_id !== $userId) {
            abort(403, 'Можно изменять только свои операции.');
        }
    }
}
