<?php

namespace App\Http\Requests\AgentRoles;

use App\Services\Ai\RunTools;
use App\Services\CurrentWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Step B (B-R5, B-R16): a custom role's name, instructions, tools (any subset of the five run tools) and, on create, its apply switch. */
class SaveAgentRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manageAgentRoles', app(CurrentWorkspace::class)->get());
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'instructions' => ['required', 'string', 'max:4000'],
            'allowed_tools' => ['required', 'array', 'min:1'],
            'allowed_tools.*' => ['string', 'distinct', Rule::in(RunTools::ALL)],
            'apply_mode' => ['sometimes', Rule::in(['propose', 'apply'])],
        ];
    }

    public function messages(): array
    {
        return ['allowed_tools.required' => 'Pick at least one tool.', 'allowed_tools.min' => 'Pick at least one tool.'];
    }
}
