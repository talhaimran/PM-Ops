<?php

namespace App\Http\Requests\Projects;

use App\Models\Project;
use App\Services\CurrentWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreProjectRequest extends FormRequest
{
    /** Before rules(): its uniqueness check would tell anyone which keys are taken. MCP uses only the rules, after its own check. */
    public function authorize(): bool
    {
        return Gate::authorize('create', Project::class)->allowed();
    }

    public function rules(): array
    {
        // MySQL's case-insensitive collation makes "unique" catch "web" vs "WEB"; the service uppercases.
        // Keys are unique per workspace, so another workspace's key is neither refused nor revealed.
        return [
            'key' => ['required', 'string', 'regex:/^[A-Za-z][A-Za-z0-9]{1,9}$/', Rule::unique('projects', 'key')->where('workspace_id', app(CurrentWorkspace::class)->id())],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:10000'],
        ];
    }

    public function messages(): array
    {
        return [
            'key.regex' => 'The key must be 2-10 characters: a letter followed by letters or digits (e.g. WEB).',
            'key.unique' => 'The key is already used by another project. Pick a different key.',
        ];
    }
}
