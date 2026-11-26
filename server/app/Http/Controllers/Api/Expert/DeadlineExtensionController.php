<?php

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expert\DeadlineExtensionRequest;
use App\Http\Resources\Expert\DeadlineHistoryResource;
use App\Models\Expert\ExpertProject;
use App\Services\Expert\ExpertDeadlineExtensionService;
use Illuminate\Http\JsonResponse;

class DeadlineExtensionController extends Controller
{
    public function index(ExpertProject $project)
    {
        $this->authorize('view', $project);

        return DeadlineHistoryResource::collection(
            $project->deadlineHistory()->with('basisMaterial')->get(),
        );
    }

    public function store(
        DeadlineExtensionRequest $request,
        ExpertProject $project,
        ExpertDeadlineExtensionService $service,
    ): JsonResponse {
        $data = $request->validated();
        $history = $service->extend(
            $project,
            $data['new_deadline'],
            $data['basis_material_public_id'] ?? null,
        );

        return response()->json(new DeadlineHistoryResource($history), 201);
    }
}
