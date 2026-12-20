<?php

namespace App\Http\Requests\Fields;

use Illuminate\Foundation\Http\FormRequest;

/** A type's fields (11-R9) in order: the shape only; IssueTypeService::setFields checks every row and the limits. */
class TypeFieldsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'fields' => ['present', 'array', 'list', 'max:100'],
            'fields.*' => ['array'],
            'fields.*.field' => ['required', 'string', 'max:40'],
            'fields.*.required' => ['sometimes', 'boolean'],
            'fields.*.on_card' => ['sometimes', 'boolean'],
            'fields.*.default' => ['sometimes', 'nullable'],
        ];
    }
}
