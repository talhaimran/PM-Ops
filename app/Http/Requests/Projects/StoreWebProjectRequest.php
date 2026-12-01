<?php

namespace App\Http\Requests\Projects;

use App\Support\ProjectTemplates;
use Illuminate\Validation\Rule;

/** The web "New project" form: the API rules plus a starter (5-R19: REST and MCP don't take it). */
class StoreWebProjectRequest extends StoreProjectRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'template' => ['nullable', Rule::in(array_keys(ProjectTemplates::all())), 'prohibits:copy_from'],
            'copy_from' => ['nullable', 'string', 'max:10'],
        ];
    }
}
