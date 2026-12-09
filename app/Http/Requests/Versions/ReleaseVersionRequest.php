<?php

namespace App\Http\Requests\Versions;

use Illuminate\Foundation\Http\FormRequest;

class ReleaseVersionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // "none" (or nothing) leaves open issues on the released version; VersionService checks the name.
            'move_open_issues_to' => ['nullable', 'string', 'max:100'],
            'release_date' => ['nullable', 'date_format:Y-m-d'],
            // Without true it is a preview that changes nothing.
            'confirm' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'release_date.date_format' => 'Dates look like 2026-12-31.',
            'confirm.boolean' => 'confirm is true (release now) or false (preview only).',
        ];
    }
}
