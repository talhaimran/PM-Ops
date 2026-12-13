<?php

namespace App\Http\Requests\IssueTypes;

use App\Services\IssueTypeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Settings → Issue types (9-R5): create needs all four fields, an edit any of them. Uniqueness and the level rules are the service's. */
class SaveIssueTypeRequest extends FormRequest
{
    public function rules(): array
    {
        $presence = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'bail', 'string', 'max:40', 'not_regex:/,/', fn ($attr, $value, $fail) => trim((string) $value) === '' && $fail('The name cannot be blank.')],
            'icon' => [$presence, Rule::in(IssueTypeService::ICONS)],
            'color' => [$presence, Rule::in(IssueTypeService::COLORS)],
            'level' => [$presence, 'integer', 'between:-1,2'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.not_regex' => 'A type name cannot contain a comma.',
            'icon.in' => 'The icon must be one of: '.implode(', ', IssueTypeService::ICONS).'.',
            'color.in' => 'The colour must be one of: '.implode(', ', IssueTypeService::COLORS).'.',
            'level.between' => 'The level must be 2 (Initiative), 1 (Epic), 0 (Story, Task, Bug) or -1 (Sub-task).',
        ];
    }
}
