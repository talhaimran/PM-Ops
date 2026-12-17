<?php

namespace App\Http\Requests\Dashboards;

use App\Enums\FilterVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** 10-R13: a dashboard's name and sharing; a PATCH sends only what changes. */
class SaveDashboardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => [$this->isMethod('PATCH') ? 'sometimes' : 'required', 'string', 'max:60'],
            'visibility' => ['sometimes', Rule::enum(FilterVisibility::class)],
            'project' => ['nullable', 'string', 'max:10'],
        ];
    }
}
