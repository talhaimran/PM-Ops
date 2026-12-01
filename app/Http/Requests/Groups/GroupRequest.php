<?php

namespace App\Http\Requests\Groups;

use App\Services\CurrentWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create or rename a group (5-R9): name up to 40 characters; handle unique in the workspace. */
class GroupRequest extends FormRequest
{
    public const HANDLE_FORMAT = 'A handle is 2 to 30 lowercase letters, digits or hyphens, starting with a letter (like design-team).';

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40'],
            'handle' => ['required', 'string', 'regex:/^[a-z][a-z0-9-]{1,29}$/', Rule::unique('groups', 'handle')
                ->where('workspace_id', app(CurrentWorkspace::class)->id())->ignore($this->route('group'))],
        ];
    }

    public function messages(): array
    {
        return ['handle.regex' => self::HANDLE_FORMAT, 'handle.unique' => 'Another group in this workspace already has the handle @:input.'];
    }
}
