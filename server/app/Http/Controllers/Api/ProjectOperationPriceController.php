<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Operation;
use App\Models\Project;
use App\Models\ProjectOperationPrice;
use App\Services\ProjectOperationPriceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ProjectOperationPriceController extends Controller
{
    public function __construct(private readonly ProjectOperationPriceService $prices) {}

    public function index(Project $project): JsonResponse
    {
        $this->authorize('view', $project);

        return response()->json($this->payload($project));
    }

    public function pinCurrent(Request $request, Project $project): JsonResponse
    {
        $this->authorize('update', $project);

        $created = $this->prices->pinCurrent($project, $request->user());

        return response()->json(['created' => $created, ...$this->payload($project)]);
    }

    public function update(Request $request, Project $project, Operation $operation): JsonResponse
    {
        $this->authorize('update', $project);

        $input = $request->validate([
            'material_id' => ['nullable', 'integer', 'min:1'],
            'price' => ['nullable', 'numeric', 'gt:0', 'max:9999999999'],
            'unit' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $pins = $this->prices->pinOperation($project, $request->user(), $operation, $input);

        return response()->json([
            'data' => $pins->map(fn (ProjectOperationPrice $pin) => $pin->load(['operation:id,name,unit', 'pinner:id,name'])->toArrayForApi())->values(),
        ]);
    }

    public function destroy(Request $request, Project $project, Operation $operation): Response
    {
        $this->authorize('update', $project);

        $materialId = $request->query('material_id');
        $this->prices->unpin($project, $operation, is_numeric($materialId) ? (int) $materialId : null);

        return response()->noContent();
    }

    public function exclude(Request $request, Project $project, Operation $operation): JsonResponse
    {
        $this->authorize('update', $project);

        $input = $request->validate([
            'note' => ['required', 'string', 'max:1000'],
        ], [
            'note.required' => 'Укажите, почему операция не считается в этом проекте.',
        ]);

        $exclusion = $this->prices->exclude($project, $request->user(), $operation, trim($input['note']));

        return response()->json(['data' => $exclusion->load(['operation:id,name,unit', 'pinner:id,name'])->toArrayForApi()]);
    }

    public function include(Project $project, Operation $operation): Response
    {
        $this->authorize('update', $project);

        $this->prices->include($project, $operation);

        return response()->noContent();
    }

    private function payload(Project $project): array
    {
        $list = $this->prices->listForProject($project);

        return [
            'pins' => $list['pins']->map->toArrayForApi()->values(),
            'exclusions' => $list['exclusions']->map->toArrayForApi()->values(),
        ];
    }
}
