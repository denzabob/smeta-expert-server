<?php

declare(strict_types=1);

namespace App\Services\Expert;

use App\Models\Expert\ExpertVolume;
use App\Models\Expert\ExpertVolumeInventoryEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ExpertVolumeInventory
{
    public function entries(ExpertVolume $volume): Builder
    {
        return ExpertVolumeInventoryEntry::query()
            ->where('expert_volume_inventory_entries.expert_volume_id', $volume->id)
            ->leftJoin('expert_project_materials as source_file', function (JoinClause $join) use ($volume): void {
                $join->on('source_file.id', '=', 'expert_volume_inventory_entries.expert_project_material_id')
                    ->where('source_file.expert_project_id', $volume->expert_project_id)
                    ->where('source_file.expert_volume_id', $volume->id)
                    ->where('source_file.extension', 'pdf');
            })
            ->select('expert_volume_inventory_entries.*', 'source_file.public_id as active_material_id');
    }

    public function save(ExpertVolume $volume, ?string $id, array $input): void
    {
        DB::transaction(function () use ($volume, $id, $input): void {
            // Serializes range changes in this volume, including checks for overlaps.
            $volume = ExpertVolume::query()->lockForUpdate()->findOrFail($volume->id);
            $entries = ExpertVolumeInventoryEntry::query()->where('expert_volume_id', $volume->id);
            $entry = $id === null
                ? new ExpertVolumeInventoryEntry
                : (clone $entries)->where('public_id', $id)->firstOrFail();

            $material = $volume->materials()->where('expert_project_id', $volume->expert_project_id)
                ->where('extension', 'pdf')->where('public_id', $input['material_id'])->lockForUpdate()->first();
            if ($material === null) {
                throw ValidationException::withMessages(['material_id' => 'Выберите PDF, который входит в этот том.']);
            }

            $from = (int) $input['first_page'];
            $to = (int) $input['last_page'];
            if ($material->pages()->whereBetween('page_number', [$from, $to])->toBase()->reorder()->count() !== $to - $from + 1) {
                throw ValidationException::withMessages(['last_page' => 'В диапазоне есть страницы, которых пока нет в индексе PDF.']);
            }

            $overlap = $entries->where('expert_project_material_id', $material->id)
                ->where('first_page', '<=', $to)->where('last_page', '>=', $from)
                ->when($entry->exists, fn (Builder $query) => $query->whereKeyNot($entry->id))
                ->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['first_page' => 'Этот диапазон пересекается с другой записью описи.']);
            }

            $entry->fill($input)->forceFill([
                'expert_volume_id' => $volume->id,
                'expert_project_material_id' => $material->id,
                'source_name' => $material->original_name,
            ])->save();
        }, attempts: 3);
    }

    public function delete(ExpertVolume $volume, string $id): void
    {
        DB::transaction(function () use ($volume, $id): void {
            ExpertVolume::query()->lockForUpdate()->findOrFail($volume->id);
            ExpertVolumeInventoryEntry::query()->where('expert_volume_id', $volume->id)
                ->where('public_id', $id)->firstOrFail()->delete();
        }, attempts: 3);
    }
}
