<?php

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expert\VolumeRequest;
use App\Http\Resources\Expert\VolumeResource;
use App\Models\Expert\ExpertProject;
use App\Models\Expert\ExpertVolume;
use App\Services\Expert\ExpertVolumeInventory;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class VolumeController extends Controller
{
    public function index(ExpertProject $project)
    {
        $this->authorize('view', $project);

        return VolumeResource::collection($project->volumes()->withCount('materials')->get());
    }

    public function store(VolumeRequest $request, ExpertProject $project): JsonResponse
    {
        $volume = $project->volumes()->create($request->validated());

        return response()->json(new VolumeResource($volume->loadCount('materials')), 201);
    }

    public function update(VolumeRequest $request, ExpertProject $project, ExpertVolume $volume): JsonResponse
    {
        abort_unless((int) $volume->expert_project_id === (int) $project->id, 404);
        $volume->update($request->validated());

        return response()->json(new VolumeResource($volume->refresh()->loadCount('materials')));
    }

    public function destroy(ExpertProject $project, ExpertVolume $volume, ExpertVolumeInventory $inventory): JsonResponse
    {
        $this->authorize('update', $project);
        abort_unless((int) $volume->expert_project_id === (int) $project->id, 404);
        DB::transaction(function () use ($volume, $inventory): void {
            $volume = ExpertVolume::query()->lockForUpdate()->findOrFail($volume->id);
            abort_if($inventory->entries($volume)->exists(), 409, 'В томе есть записи описи. Удалите их перед удалением тома.');
            $volume->delete();
        }, attempts: 3);

        return response()->json(null, 204);
    }
}
