<?php

namespace App\Http\Controllers\Api\Expert;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expert\QuestionRequest;
use App\Http\Resources\Expert\QuestionResource;
use App\Models\Expert\ExpertProject;
use App\Models\Expert\ExpertQuestion;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class QuestionController extends Controller
{
    public function index(ExpertProject $project)
    {
        $this->authorize('view', $project);

        return QuestionResource::collection($this->withCaseSheets($project)->get());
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

            return $this->withCaseSheets($project)->findOrFail($question->id);
        });

        return response()->json(new QuestionResource($question), 201);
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

            return $this->withCaseSheets($project)->findOrFail($question->id);
        });

        return response()->json(new QuestionResource($question));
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

    private function withCaseSheets(ExpertProject $project): HasMany
    {
        $query = $project->questions();
        $query->reorder('expert_questions.number')
            ->leftJoin('expert_project_materials as source_file', function ($join): void {
                $join->on('source_file.public_id', '=', 'expert_questions.source_material_public_id')
                    ->on('source_file.expert_project_id', '=', 'expert_questions.expert_project_id')
                    ->where('source_file.extension', 'pdf');
            })
            ->leftJoin('expert_volumes as source_volume', function ($join): void {
                $join->on('source_volume.id', '=', 'source_file.expert_volume_id')
                    ->on('source_volume.expert_project_id', '=', 'expert_questions.expert_project_id');
            })
            ->leftJoin('expert_material_pages as source_page', function ($join): void {
                $join->on('source_page.expert_project_material_id', '=', 'source_file.id')
                    ->on('source_page.page_number', '=', 'expert_questions.source_page_number');
            })
            ->leftJoin('expert_material_page_sheets as source_sheet', function ($join): void {
                $join->on('source_sheet.expert_material_page_id', '=', 'source_page.id')
                    ->on('source_sheet.expert_volume_id', '=', 'source_volume.id');
            })
            ->select(['expert_questions.*', 'source_volume.number as case_volume_number', 'source_sheet.sheet_number as case_sheet_number', 'source_sheet.side as case_sheet_side'])
            ->with(['sourceMaterial', 'researchObjects', 'findings']);

        return $query;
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
