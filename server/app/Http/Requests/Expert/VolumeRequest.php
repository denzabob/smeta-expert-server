<?php

namespace App\Http\Requests\Expert;

use App\Models\Expert\ExpertProject;
use App\Models\Expert\ExpertVolume;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class VolumeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        return $project instanceof ExpertProject && $this->user()->can('update', $project);
    }

    public function rules(): array
    {
        $project = $this->route('project');
        $volume = $this->route('volume');
        $numberRule = Rule::unique('expert_volumes', 'number')->where('expert_project_id', $project?->id);
        if ($volume instanceof ExpertVolume) {
            $numberRule->ignore($volume->id);
        }

        return [
            'number' => [$this->isMethod('post') ? 'required' : 'sometimes', 'integer', 'min:1', $numberRule],
            'title' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:255'],
            'sheet_from' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'sheet_to' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var ExpertVolume|null $volume */
            $volume = $this->route('volume');
            $sheetFrom = $this->input('sheet_from', $volume?->sheet_from);
            $sheetTo = $this->input('sheet_to', $volume?->sheet_to);

            if ($sheetFrom !== null && $sheetTo !== null && (int) $sheetTo < (int) $sheetFrom) {
                $validator->errors()->add('sheet_to', 'Последний лист не может быть меньше первого.');
            }
        }];
    }
}
