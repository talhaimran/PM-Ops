<?php

namespace App\Http\Requests\Versions;

use Illuminate\Foundation\Http\FormRequest;

class StoreVersionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // No comma (activity diffs join names with ", ") and no slash (REST paths).
            'name' => ['required', 'string', 'max:60', 'not_regex:/[,\/]/'],
            'description' => ['nullable', 'string', 'max:10000'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'release_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.not_regex' => "A version name can't contain a comma or a slash (names are joined with commas and used in REST paths).",
            'start_date.date_format' => 'Dates look like 2026-12-31.',
            'release_date.date_format' => 'Dates look like 2026-12-31.',
        ];
    }
}
