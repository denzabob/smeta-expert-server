<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Http\Resources\Expert\VolumeInventoryResource;
use App\Models\Expert\ExpertProject;
use App\Models\Expert\ExpertVolume;
use App\Services\Expert\ExpertVolumeInventory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

final class VolumeInventoryController extends Controller
{
    public function __construct(private readonly ExpertVolumeInventory $inventory) {}

    public function index(Request $request, ExpertProject $project, ExpertVolume $volume): AnonymousResourceCollection
    {
        $this->authorize('view', $project);
        $this->ensureVolume($project, $volume);
        $input = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']]);

        return VolumeInventoryResource::collection($this->inventory->entries($volume)
            ->orderBy('expert_volume_inventory_entries.source_name')
            ->orderBy('expert_volume_inventory_entries.expert_project_material_id')
            ->orderBy('expert_volume_inventory_entries.first_page')
            ->orderBy('expert_volume_inventory_entries.id')
            ->paginate($input['per_page'] ?? 50));
    }

    public function store(Request $request, ExpertProject $project, ExpertVolume $volume): Response
    {
        $this->authorize('update', $project);
        $this->ensureVolume($project, $volume);
        $this->inventory->save($volume, null, $this->validateEntry($request));

        return response()->noContent();
    }

    public function update(Request $request, ExpertProject $project, ExpertVolume $volume, string $entry): Response
    {
        $this->authorize('update', $project);
        $this->ensureVolume($project, $volume);
        $this->inventory->save($volume, $entry, $this->validateEntry($request));

        return response()->noContent();
    }

    public function destroy(ExpertProject $project, ExpertVolume $volume, string $entry): Response
    {
        $this->authorize('update', $project);
        $this->ensureVolume($project, $volume);
        $this->inventory->delete($volume, $entry);

        return response()->noContent();
    }

    private function ensureVolume(ExpertProject $project, ExpertVolume $volume): void
    {
        abort_unless((int) $volume->expert_project_id === (int) $project->id, 404);
    }

    private function validateEntry(Request $request): array
    {
        return $request->validate([
            'material_id' => ['required', 'uuid'],
            'first_page' => ['required', 'integer', 'between:1,4294967295'],
            'last_page' => ['required', 'integer', 'gte:first_page', 'between:1,4294967295'],
            'title' => ['required', 'string', 'max:255'],
            'document_type' => ['required', 'string', 'max:100'],
            'document_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'document_number' => ['nullable', 'string', 'max:100'],
            'author' => ['nullable', 'string', 'max:255'],
        ]) + ['document_date' => null, 'document_number' => null, 'author' => null];
    }
}
