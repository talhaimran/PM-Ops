<?php

namespace App\Http\Requests\Board;

use App\Models\BoardPreference;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** 10-R11: one person's board view (web only); density null means automatic (compact above 12 cards). */
class BoardPreferenceRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'swimlanes' => ['sometimes', 'required', Rule::in(BoardPreference::SWIMLANES)],
            'density' => ['sometimes', 'nullable', Rule::in(BoardPreference::DENSITIES)],
        ];
    }

    public function messages(): array
    {
        return [
            'swimlanes.in' => 'Swimlanes are none, assignee, epic or priority.',
            'density.in' => 'Density is comfortable, compact, or empty for automatic.',
        ];
    }
}
