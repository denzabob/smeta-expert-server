<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\Smeta\ProjectOperationsReader;
use Illuminate\Http\JsonResponse;

class ProjectsOperationsController extends Controller
{
    public function index(Project $project, ProjectOperationsReader $operations): JsonResponse
    {
        abort_unless((int) $project->user_id === (int) auth()->id(), 404);
        $this->authorize('view', $project);

        return response()->json($operations->read($project));
    }
}
