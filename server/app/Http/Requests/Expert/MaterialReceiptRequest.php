<?php

namespace App\Http\Requests\Expert;

use App\Models\Expert\ExpertProjectMaterial;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MaterialReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        $material = $this->route('material');

        return $material instanceof ExpertProjectMaterial
            && $this->user()->can('update', $material->project);
    }

    public function rules(): array
    {
        /** @var ExpertProjectMaterial|null $material */
        $material = $this->route('material');

        return [
            'source' => ['required', Rule::in(ExpertProjectMaterial::SOURCES)],
            'received_at' => ['required', 'date_format:Y-m-d'],
            'received_via' => ['required', Rule::in(ExpertProjectMaterial::RECEIVED_VIA)],
            'cover_material_public_id' => [
                'sometimes', 'nullable', 'uuid',
                Rule::exists('expert_project_materials', 'public_id')
                    ->where('expert_project_id', $material?->expert_project_id)
                    ->where('category', 'document'),
                Rule::notIn([$material?->public_id]),
            ],
        ];
    }
}
