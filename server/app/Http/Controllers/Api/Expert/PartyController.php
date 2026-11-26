<?php

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expert\PartyRequest;
use App\Http\Resources\Expert\PartyResource;
use App\Models\Expert\ExpertParty;
use App\Models\Expert\ExpertProject;
use Illuminate\Http\JsonResponse;

class PartyController extends Controller
{
    public function index(ExpertProject $project)
    {
        $this->authorize('view', $project);

        return PartyResource::collection($project->parties()->orderBy('id')->get());
    }

    public function store(PartyRequest $request, ExpertProject $project): JsonResponse
    {
        $party = $project->parties()->create($request->validated());

        return response()->json(new PartyResource($party), 201);
    }

    public function update(PartyRequest $request, ExpertParty $party): PartyResource
    {
        $party->update($request->validated());

        return new PartyResource($party->refresh());
    }

    public function destroy(PartyRequest $request, ExpertParty $party): JsonResponse
    {
        $party->delete();

        return response()->json(null, 204);
    }
}
