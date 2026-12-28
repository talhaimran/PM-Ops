<?php

namespace App\Http\Requests\Projects;

use App\Services\CurrentWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** A project's category, or null for none: one of this workspace's. */
class AssignCategoryRequest extends FormRequest
{
    /** Before rules(): its lookup would tell anyone which categories exist. */
    public function authorize(): bool
    {
        return Gate::authorize('manageCategories', app(CurrentWorkspace::class)->get())->allowed();
    }

    public function rules(): array
    {
        return ['category_id' => ['present', 'nullable', 'integer', Rule::exists('project_categories', 'id')->where('workspace_id', app(CurrentWorkspace::class)->id())]];
    }
}
