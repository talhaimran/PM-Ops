<?php

namespace App\Http\Requests\Dashboards;

use App\Services\DashboardService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** 10-R14: a widget's type (on add) and settings; DashboardService checks the settings for the type. */
class SaveWidgetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => [$this->isMethod('PATCH') ? 'prohibited' : 'required', 'string', Rule::in(DashboardService::TYPES)],
            'settings' => ['nullable', 'array'],
        ];
    }
}
