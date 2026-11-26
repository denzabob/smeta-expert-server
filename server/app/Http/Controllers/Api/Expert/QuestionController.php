<?php

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expert\QuestionRequest;
use App\Http\Resources\Expert\QuestionResource;
use App\Models\Expert\ExpertProject;
use App\Models\Expert\ExpertQuestion;
use Illuminate\Support\Arr;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class QuestionController extends Controller
{
    public function index(ExpertProject $project)
    {
        $this->authorize('view', $project);

        return QuestionResource::collection($project->questions()->with(['sourceMaterial', 'researchObjects', 'findings'])->get());
    }

    public function store(QuestionRequest $request, ExpertProject $project): JsonResponse
    {
        $data = $request->validated();
        $researchObjectIds = Arr::pull($data, 'research_object_public_ids', []);
        $findingIds = Arr::pull($data, 'finding_public_ids', []);
        $question = DB::transaction(function () use ($project, $data, $researchObjectIds, $findingIds) {
            $question = $project->questions()->create($data);
            $question->researchObjects()->sync($project->researchObjects()->whereIn('public_id', $researchObjectIds)->pluck('id'));
            $question->findings()->sync($project->findings()->whereIn('public_id', $findingIds)->pluck('id'));
            $this->syncLegacyQuestions($project);

            return $question->load(['sourceMaterial', 'researchObjects', 'findings']);
        });

        return response()->json(new QuestionResource($question->load(['sourceMaterial', 'researchObjects', 'findings'])), 201);
    }

    public function update(QuestionRequest $request, ExpertProject $project, ExpertQuestion $question): JsonResponse
    {
        abort_unless((int) $question->expert_project_id === (int) $project->id, 404);
        $data = $request->validated();
        $question = DB::transaction(function () use ($project, $question, $data) {
            if (Arr::exists($data, 'research_object_public_ids')) {
                $ids = Arr::pull($data, 'research_object_public_ids');
                $question->researchObjects()->sync($project->researchObjects()->whereIn('public_id', $ids)->pluck('id'));
            }
            if (Arr::exists($data, 'finding_public_ids')) {
                $ids = Arr::pull($data, 'finding_public_ids');
                $question->findings()->sync($project->findings()->whereIn('public_id', $ids)->pluck('id'));
            }
            $question->update($data);
            $this->syncLegacyQuestions($project);

            return $question->refresh()->load(['sourceMaterial', 'researchObjects', 'findings']);
        });

        return response()->json(new QuestionResource($question->refresh()->load(['sourceMaterial', 'researchObjects', 'findings'])));
    }

    public function destroy(ExpertProject $project, ExpertQuestion $question): JsonResponse
    {
        $this->authorize('update', $project);
        abort_unless((int) $question->expert_project_id === (int) $project->id, 404);
        DB::transaction(function () use ($question, $project): void {
            $question->delete();
            $this->syncLegacyQuestions($project);
        });

        return response()->json(null, 204);
    }

    private function syncLegacyQuestions(ExpertProject $project): void
    {
        $questions = $project->questions()->orderBy('number')->get();
        $project->forceFill(['research_questions' => $questions->map(fn (ExpertQuestion $question) => [
            'id' => $question->public_id,
            'order' => $question->number,
            'text' => $question->text_verbatim,
        ])->values()->all()])->save();
    }
}
