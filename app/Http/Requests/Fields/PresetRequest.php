<?php

namespace App\Http\Requests\Fields;

use App\Services\IssueTypeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** "Add Spike" / "Add Incident" (11-R4): one of IssueTypeService::PRESETS. */
class PresetRequest extends FormRequest
{
    public function rules(): array
    {
        return ['preset' => ['required', 'string', Rule::in(array_keys(IssueTypeService::PRESETS))]];
    }

    public function messages(): array
    {
        return ['preset.in' => 'Presets: '.implode(', ', array_keys(IssueTypeService::PRESETS)).'.'];
    }
}
