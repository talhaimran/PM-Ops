<?php

namespace App\Http\Requests\Fields;

use App\Services\CurrentWorkspace;
use App\Services\IssueTypeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** "Add Spike" / "Add Incident" (11-R4): one of IssueTypeService::PRESETS. */
class PresetRequest extends FormRequest
{
    /** Before rules(): a Viewer gets 403, not a 422 that describes the form. */
    public function authorize(): bool
    {
        return Gate::authorize('manageIssueTypes', app(CurrentWorkspace::class)->get())->allowed();
    }

    public function rules(): array
    {
        return ['preset' => ['required', 'string', Rule::in(array_keys(IssueTypeService::PRESETS))]];
    }

    public function messages(): array
    {
        return ['preset.in' => 'Presets: '.implode(', ', array_keys(IssueTypeService::PRESETS)).'.'];
    }
}
