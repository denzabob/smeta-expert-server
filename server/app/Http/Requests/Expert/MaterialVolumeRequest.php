<?php

namespace App\Http\Requests\Expert;

use App\Models\Expert\ExpertProjectMaterial;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MaterialVolumeRequest extends FormRequest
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
            'volume_public_id' => [
                'sometimes', 'nullable', 'uuid',
                Rule::exists('expert_volumes', 'public_id')->where('expert_project_id', $material?->expert_project_id),
            ],
        ];
    }
}
