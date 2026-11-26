<?php
namespace App\Http\Controllers\Api\Expert;
use App\Http\Controllers\Controller; use App\Http\Requests\Expert\ProjectRequest; use App\Http\Resources\Expert\ProjectResource; use App\Models\Expert\ExpertProject; use App\Services\Expert\ExpertProjectService; use Illuminate\Http\Request;
class ProjectController extends Controller
{
    public function __construct(private readonly ExpertProjectService $service) {}
    public function index(Request $request) { $this->authorize('viewAny',ExpertProject::class); return ProjectResource::collection(ExpertProject::where('user_id',$request->user()->id)->withCount(['researchObjects','conversations','materials','findings'])->latest('updated_at')->get()); }
    public function store(ProjectRequest $request) { $this->authorize('create',ExpertProject::class); return response()->json(new ProjectResource($this->service->create((int)$request->user()->id,$request->validated())),201); }
    public function show(ExpertProject $project) { $this->authorize('view',$project); return response()->json(new ProjectResource($project->load(['researchObjects.planMaterial','conversations'=>fn($q)=>$q->withCount('messages'),'materials.volume','findings.researchObject','findings.materials','parties','deadlineHistory.basisMaterial','invoiceMaterial','questions.sourceMaterial'])->loadCount(['researchObjects','conversations','materials','findings']))); }
    public function update(ProjectRequest $request,ExpertProject $project) {
        $this->authorize('update',$project);
        $data=$request->validated();
        unset($data['initial_research_object']);
        $hasLegacyQuestions=array_key_exists('research_questions',$data);
        $legacyQuestions=$data['research_questions'] ?? [];
        $project->update($data);
        if ($hasLegacyQuestions) {
            $hasManagedQuestions=$project->questions()->where(function ($query) {
                $query->whereNotNull('origin')->orWhereNotNull('text_working')->orWhereNotNull('source_material_public_id')
                    ->orWhere('status','!=','not_started');
            })->exists();
            if (! $hasManagedQuestions) {
                $project->questions()->delete();
                $number=0;
                foreach ((array) $legacyQuestions as $question) {
                    $text=is_array($question) ? trim((string) ($question['text'] ?? '')) : trim((string) $question);
                    if ($text === '') continue;
                    $project->questions()->create(['number'=>++$number,'text_verbatim'=>$text,'status'=>'not_started']);
                }
            } else {
                $this->syncLegacyQuestionProjection($project);
            }
        }
        return response()->json(new ProjectResource($project->refresh()->load('questions.sourceMaterial')));
    }
    public function destroy(ExpertProject $project) { $this->authorize('delete',$project); $this->service->delete($project); return response()->noContent(); }

    private function syncLegacyQuestionProjection(ExpertProject $project): void
    {
        $project->forceFill(['research_questions'=>$project->questions()->orderBy('number')->get()
            ->map(fn ($question)=>['id'=>$question->public_id,'order'=>$question->number,'text'=>$question->text_verbatim])
            ->values()->all()])->save();
    }
}
