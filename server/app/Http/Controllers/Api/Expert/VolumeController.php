<?php

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expert\VolumeRequest;
use App\Http\Resources\Expert\VolumeResource;
use App\Models\Expert\ExpertProject;
use App\Models\Expert\ExpertVolume;
use Illuminate\Http\JsonResponse;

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

    public function destroy(ExpertProject $project, ExpertVolume $volume): JsonResponse
    {
        $this->authorize('update', $project);
        abort_unless((int) $volume->expert_project_id === (int) $project->id, 404);
        $volume->delete();

        return response()->json(null, 204);
    }
}
