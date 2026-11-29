<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Services\Admin\AdminUserService;
use App\Services\Smeta\ProjectOperationsReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class AdminUserProjectsController extends Controller
{
    public function __construct(private readonly AdminUserService $users) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $projects = $this->projectsForUser($id)
            ->select('id', 'public_id', 'number', 'address', 'archived_at', 'updated_at')
            ->withCount('positions')
            ->with(['latestRevision' => fn ($query) => $query->select(
                'project_revisions.id',
                'project_revisions.project_id',
                'project_revisions.number',
                'project_revisions.status',
            )])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(20, page: $validated['page'] ?? 1);

        $this->audit($request, $id, 'view_user_projects', ['page' => $projects->currentPage()]);

        return $this->privateResponse([
            'projects' => $projects->items(),
            'pagination' => [
                'current_page' => $projects->currentPage(),
                'last_page' => $projects->lastPage(),
                'total' => $projects->total(),
            ],
        ]);
    }

    public function show(Request $request, int $id, string $publicId, ProjectOperationsReader $operations): JsonResponse
    {
        $project = $this->projectsForUser($id)->where('public_id', $publicId)->firstOrFail();
        $project->load([
            'region:id,region_name',
            'positions' => fn ($query) => $query->orderBy('id'),
            'positions.material:id,name',
            'positions.edgeMaterial:id,name',
            'positions.facadeMaterial:id,name',
            'positions.finishedProductSpecification:id,name',
            'positions.detailType:id,name',
            'fittings.material:id,name',
            'expenses',
            'laborWorks',
            'revisions:id,project_id,number,status,created_at',
        ]);

        $data = [
            'project' => [
                ...$project->only(['public_id', 'number', 'address', 'expert_name', 'created_at', 'updated_at', 'archived_at']),
                'region' => $project->region?->region_name,
            ],
            'positions' => $project->positions->map(fn ($position) => [
                ...$position->only(['id', 'kind', 'width', 'length', 'quantity', 'edge_scheme']),
                'name' => $position->custom_name ?: $position->detailType?->name,
                'material' => $position->isFacade()
                    ? ($position->finishedProductSpecification?->name ?? $position->facadeMaterial?->name ?? $position->decor_label)
                    : $position->material?->name,
                'edge_material' => $position->edgeMaterial?->name,
            ]),
            'operations' => array_map(
                fn (array $operation) => Arr::only($operation, ['name', 'source', 'unit', 'quantity', 'effective_price', 'amount', 'note']),
                $operations->read($project),
            ),
            'fittings' => $project->fittings->map(fn ($fitting) => [
                ...$fitting->only(['id', 'article', 'unit', 'quantity', 'unit_price']),
                'name' => $fitting->name ?: $fitting->material?->name,
            ]),
            'labor_works' => $project->laborWorks->map(fn ($work) => [
                ...$work->only(['id', 'title', 'basis', 'hours', 'rate_per_hour']),
                'cost' => $work->cost,
            ]),
            'expenses' => $project->expenses->map->only(['id', 'name', 'description', 'amount']),
            'revisions' => $project->revisions->map->only(['id', 'number', 'status', 'created_at']),
        ];

        $this->audit($request, $id, 'view_user_project', ['project_id' => $project->id]);

        return $this->privateResponse($data);
    }

    private function projectsForUser(int $id): Builder
    {
        User::query()->findOrFail($id, ['id']);

        return Project::query()->without('profileRates')->where('user_id', $id);
    }

    private function audit(Request $request, int $id, string $action, array $details): void
    {
        $this->users->audit($request->user()->id, $id, $action, details: $details, ip: $request->ip());
    }

    private function privateResponse(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
