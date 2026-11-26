<?php
namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expert\ResearchObjectRequest;
use App\Http\Resources\Expert\ResearchObjectResource;
use App\Models\Expert\ExpertProject;
use App\Models\Expert\ExpertProjectMaterial;
use App\Models\Expert\ExpertResearchObject;
use Illuminate\Support\Arr;

class ResearchObjectController extends Controller
{
    public function index(ExpertProject $project)
    {
        $this->authorize('view', $project);

        return ResearchObjectResource::collection($project->researchObjects()->with('planMaterial')->get());
    }

    public function store(ResearchObjectRequest $request, ExpertProject $project)
    {
        $data = $request->validated();
        $planMaterialPublicId = Arr::pull($data, 'plan_material_public_id');
        $object = $project->researchObjects()->make($data);

        if ($planMaterialPublicId) {
            $object->planMaterial()->associate(
                $project->materials()->where('public_id', $planMaterialPublicId)->firstOrFail(),
            );
        }

        $object->save();

        return response()->json(new ResearchObjectResource($object->load('planMaterial')), 201);
    }

    public function update(ResearchObjectRequest $request, ExpertResearchObject $researchObject)
    {
        $data = $request->validated();
        $planMaterialWasProvided = Arr::exists($data, 'plan_material_public_id');
        $planMaterialPublicId = Arr::pull($data, 'plan_material_public_id');
        $researchObject->fill($data);

        if ($planMaterialWasProvided) {
            $material = $planMaterialPublicId
                ? $researchObject->project->materials()->where('public_id', $planMaterialPublicId)->firstOrFail()
                : null;
            $researchObject->planMaterial()->associate($material);
        }

        $researchObject->save();

        return response()->json(new ResearchObjectResource($researchObject->load('planMaterial')));
    }

    public function destroy(ExpertResearchObject $researchObject)
    {
        $this->authorize('update', $researchObject->project);
        $researchObject->delete();

        return response()->noContent();
    }
}
