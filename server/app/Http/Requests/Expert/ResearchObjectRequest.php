<?php
namespace App\Http\Requests\Expert;

use App\Models\Expert\ExpertProject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResearchObjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->project();

        return $project !== null && $this->user()->can('update', $project);
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        $project = $this->project();

        return [
            'name' => [$required, 'string', 'max:255'],
            'type' => ['nullable', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:10000'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'address' => ['nullable', 'string', 'max:500'],
            'cadastral_numbers' => ['nullable', 'array', 'list', 'max:100'],
            'cadastral_numbers.*' => ['required', 'string', 'max:100'],
            'characteristics' => ['nullable', 'string', 'max:10000'],
            'plan_material_public_id' => [
                'sometimes',
                'nullable',
                'uuid',
                Rule::exists('expert_project_materials', 'public_id')
                    ->where('expert_project_id', $project?->id)
                    ->whereIn('category', ['document', 'image']),
            ],
            'plan_reference' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function project(): ?ExpertProject
    {
        $project = $this->route('project') ?? $this->route('researchObject')?->project;

        return $project instanceof ExpertProject ? $project : null;
    }
}
