<?php
namespace App\Http\Requests\Expert;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
class ProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        return ! $project || $this->user()->can('update', $project);
    }
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        $project = $this->route('project');
        $judicial = $this->input('work_type', $project?->work_type) === 'court_expertise';
        $courtOnly = Rule::prohibitedIf(! $judicial);

        return [
            'name' => [$required, 'string', 'max:255'],
            'domain' => [$required, 'string', Rule::in(['commodity', 'construction', 'other'])],
            'work_type' => [$required, 'string', Rule::in(['pretrial_research', 'court_expertise', 'specialist_opinion', 'review', 'inspection_act', 'report', 'other'])],
            'customer' => ['nullable', 'string', 'max:255'], 'object_summary' => ['nullable', 'string', 'max:20000'],
            'address' => ['nullable', 'string', 'max:500'], 'research_date' => ['nullable', 'date'],
            'received_at' => ['nullable', 'date_format:Y-m-d'],
            'issued_at' => ['nullable', 'date_format:Y-m-d'],
            'procedure_basis' => ['nullable', 'string', 'max:255'],
            'case_number' => [$courtOnly, 'nullable', 'string', 'max:255'],
            'court_name' => [$courtOnly, 'nullable', 'string', 'max:255'],
            'judge' => [$courtOnly, 'nullable', 'string', 'max:255'],
            'expert_organization' => [$courtOnly, 'nullable', 'string', 'max:255'],
            'ruling_date' => [$courtOnly, 'nullable', 'date_format:Y-m-d'],
            'expertise_kind' => [$courtOnly, 'nullable', Rule::in(['primary', 'additional', 'repeat'])],
            'expertise_composition' => [$courtOnly, 'nullable', Rule::in(['single', 'commission', 'complex'])],
            'appointed_experts' => [$courtOnly, 'nullable', 'array', 'list', 'max:100'],
            'appointed_experts.*' => ['required', 'string', 'max:255'],
            'ruling_material_public_id' => [
                'bail', Rule::prohibitedIf(! $judicial || ! $project), 'nullable', 'uuid',
                Rule::exists('expert_project_materials', 'public_id')->where('expert_project_id', $project?->id),
            ],
            'contract_number' => ['nullable', 'string', 'max:255'],
            'contract_date' => ['nullable', 'date_format:Y-m-d'],
            'contract_subject' => ['nullable', 'string', 'max:5000'],
            'cost' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'payment_status' => ['nullable', Rule::in(['unpaid', 'partial', 'paid'])],
            'invoice_material_public_id' => [
                'bail', Rule::prohibitedIf(! $project), 'nullable', 'uuid',
                Rule::exists('expert_project_materials', 'public_id')
                    ->where('expert_project_id', $project?->id)
                    ->whereIn('category', ['document', 'image']),
            ],
            'research_questions' => ['nullable', 'array', 'max:100'],
            'research_questions.*.id' => ['required_with:research_questions', 'string', 'max:64'],
            'research_questions.*.order' => ['required_with:research_questions', 'integer', 'min:0'],
            'research_questions.*.text' => ['required_with:research_questions', 'string', 'max:5000'],
            'status' => ['sometimes', 'string', Rule::in(['draft', 'active', 'review', 'completed'])],
            'initial_research_object' => ['sometimes', 'array'],
            'initial_research_object.name' => ['required_with:initial_research_object', 'string', 'max:255'],
            'initial_research_object.type' => ['nullable', 'string', 'max:64'],
            'initial_research_object.description' => ['nullable', 'string', 'max:10000'],
            'initial_research_object.sort_order' => ['sometimes', 'integer', 'min:0'],
            'initial_research_object.address' => ['nullable', 'string', 'max:500'],
            'initial_research_object.cadastral_numbers' => ['nullable', 'array', 'list', 'max:100'],
            'initial_research_object.cadastral_numbers.*' => ['required', 'string', 'max:100'],
            'initial_research_object.characteristics' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
