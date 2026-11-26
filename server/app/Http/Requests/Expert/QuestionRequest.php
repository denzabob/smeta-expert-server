<?php

namespace App\Http\Requests\Expert;

use App\Models\Expert\ExpertQuestion;
use App\Models\Expert\ExpertProject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class QuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        return $project instanceof ExpertProject && $this->user()->can('update', $project);
    }

    public function rules(): array
    {
        $project = $this->route('project');
        $question = $this->route('question');
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        $numberRule = Rule::unique('expert_questions', 'number')->where('expert_project_id', $project?->id);
        if ($question instanceof ExpertQuestion) {
            $numberRule->ignore($question->id);
        }

        $reason = $this->input('impossible_reason', $question?->impossible_reason);
        $status = $this->input('status', $question?->status ?? 'not_started');

        return [
            'number' => [$required, 'integer', 'min:1', $numberRule],
            'text_verbatim' => [$required, 'string', 'max:10000'],
            'text_working' => ['nullable', 'string', 'max:10000'],
            'source_material_public_id' => [
                'nullable', 'uuid', 'required_with:source_page_number',
                Rule::exists('expert_project_materials', 'public_id')
                    ->where('expert_project_id', $project?->id)
                    ->whereIn('category', ['document', 'image']),
            ],
            'source_page_number' => ['nullable', 'integer', 'min:1', 'required_with:source_material_public_id'],
            'origin' => [$this->isMethod('post') ? 'required' : 'sometimes', Rule::in(ExpertQuestion::ORIGINS)],
            'status' => ['sometimes', Rule::in(ExpertQuestion::STATUSES)],
            'impossible_reason' => [Rule::requiredIf($status === 'impossible_to_answer' && ! $reason), 'nullable', 'string', 'max:10000'],
            'research_object_public_ids' => ['sometimes', 'array', 'list', 'max:100'],
            'research_object_public_ids.*' => [
                'required', 'uuid', 'distinct',
                Rule::exists('expert_research_objects', 'public_id')->where('expert_project_id', $project?->id),
            ],
            'finding_public_ids' => ['sometimes', 'array', 'list', 'max:500'],
            'finding_public_ids.*' => [
                'required', 'uuid', 'distinct',
                Rule::exists('expert_findings', 'public_id')->where('expert_project_id', $project?->id),
            ],
        ];
    }
}
