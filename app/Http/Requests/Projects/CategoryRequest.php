<?php

namespace App\Http\Requests\Projects;

use App\Services\CurrentWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Create or rename a project category (5-R6): up to 40 characters, unique in the workspace. */
class CategoryRequest extends FormRequest
{
    /** Before rules(): its uniqueness check would tell anyone which names are taken. */
    public function authorize(): bool
    {
        return Gate::authorize('manageCategories', app(CurrentWorkspace::class)->get())->allowed();
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40', Rule::unique('project_categories', 'name')
                ->where('workspace_id', app(CurrentWorkspace::class)->id())->ignore($this->route('category'))],
        ];
    }

    public function messages(): array
    {
        return ['name.unique' => 'A category with this name already exists.'];
    }
}
