<?php

namespace App\Http\Requests\Fields;

use App\Services\CurrentWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** A type's fields (11-R9) in order: the shape only; IssueTypeService::setFields checks every row and the limits. */
class TypeFieldsRequest extends FormRequest
{
    /** Before rules(): a Viewer gets 403, not a 422 that describes the form. */
    public function authorize(): bool
    {
        return Gate::authorize('manageIssueTypes', app(CurrentWorkspace::class)->get())->allowed();
    }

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
