<?php

namespace App\Http\Requests\Groups;

use Illuminate\Foundation\Http\FormRequest;

/** People to add to a group, by email (5-R9). */
class AddGroupMembersRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'emails' => ['required', 'array', 'min:1', 'max:50'],
            'emails.*' => ['required', 'string', 'email', 'max:255'],
        ];
    }
}
