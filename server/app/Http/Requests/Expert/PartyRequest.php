<?php

namespace App\Http\Requests\Expert;

use App\Models\Expert\ExpertParty;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PartyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $party = $this->route('party');
        $project = $this->route('project');

        return $party
            ? $this->user()->can('update', $party->project)
            : $this->user()->can('update', $project);
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'role' => [$required, 'string', Rule::in(ExpertParty::ROLES)],
            'name' => [$required, 'string', 'max:255'],
            'inn_ogrn' => ['nullable', 'string', 'max:20'],
            'contacts' => ['nullable', 'array:phone,email,address'],
            'contacts.phone' => ['nullable', 'string', 'max:64'],
            'contacts.email' => ['nullable', 'email', 'max:255'],
            'contacts.address' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
