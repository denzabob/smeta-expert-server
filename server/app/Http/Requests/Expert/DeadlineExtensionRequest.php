<?php

namespace App\Http\Requests\Expert;

use App\Models\Expert\ExpertProject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DeadlineExtensionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('project'));
    }

    public function rules(): array
    {
        $project = $this->route('project');
        $newDeadline = ['required', 'date_format:Y-m-d'];
        if ($project instanceof ExpertProject && $project->deadline_at) {
            $newDeadline[] = 'after:'.$project->deadline_at->toDateString();
        }

        return [
            'new_deadline' => $newDeadline,
            'basis_material_public_id' => [
                'nullable',
                'uuid',
                Rule::exists('expert_project_materials', 'public_id')
                    ->where('expert_project_id', $project instanceof ExpertProject ? $project->id : null)
                    ->whereIn('category', ['document', 'image']),
            ],
        ];
    }
}
