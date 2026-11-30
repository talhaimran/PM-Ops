<?php

namespace App\Http\Requests\SavedFilters;

use App\Enums\FilterVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Step 4: a saved filter's name, filter and sharing; a PATCH sends only what changes. The filter itself is checked by FilterService. */
class SaveFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $presence = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'name' => [$presence, 'string', 'max:60'],
            'filter' => [$presence, 'array'],
            'visibility' => [$presence, Rule::enum(FilterVisibility::class)],
            'project' => ['nullable', 'string', 'max:10'],
        ];
    }
}
