<?php

namespace App\Http\Requests\AgentRuns;

use App\Services\AgentRunService;

/** Step B (B-R10): one run per issue selected in the list view, at most 25, none twice. */
class StartManyRequest extends StartRunRequest
{
    public function rules(): array
    {
        return [
            'issues' => ['required', 'array', 'min:1', 'max:'.AgentRunService::MAX_BATCH],
            'issues.*' => ['required', 'string', 'distinct:ignore_case', 'max:30'],
            ...parent::rules(),
        ];
    }

    public function messages(): array
    {
        return [...parent::messages(), 'issues.max' => 'Choose at most '.AgentRunService::MAX_BATCH.' issues.', 'issues.required' => 'Choose at least one issue.', 'issues.min' => 'Choose at least one issue.'];
    }
}
