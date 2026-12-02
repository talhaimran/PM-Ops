<?php

namespace App\Http\Requests\Groups;

use App\Enums\ProjectRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Add a group to a project with one role (5-R9): the group by its handle. */
class AttachGroupRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'group' => ['required', 'string', 'max:31'],
            'role' => ['required', Rule::enum(ProjectRole::class)],
        ];
    }

    public function messages(): array
    {
        return ['role.enum' => 'The role must be one of: '.implode(', ', ProjectRole::values()).'.'];
    }
}
