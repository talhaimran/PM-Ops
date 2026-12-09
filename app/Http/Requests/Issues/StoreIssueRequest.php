<?php

namespace App\Http\Requests\Issues;

use App\Enums\IssuePriority;
use App\Enums\IssueType;
use App\Enums\Resolution;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreIssueRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:65535'],
            'type' => [Rule::enum(IssueType::class)],
            'priority' => [Rule::enum(IssuePriority::class)],
            'status' => ['string', 'max:100'],
            // Spec 7.4: only with a Done status; Duplicate needs the original's key.
            'resolution' => ['nullable', Rule::enum(Resolution::class)],
            'duplicate_of' => ['nullable', 'string', 'max:30'],
            'assignee' => ['nullable', 'string', 'max:255'],
            // 5-R13: the Team, a group on the project by name (or handle); null clears it.
            'group' => ['nullable', 'string', 'max:40'],
            'labels' => ['nullable', 'array', 'max:20'],
            'labels.*' => ['string', 'max:50'],
            // 8-R5: names (or ids) of this project's versions; IssueService resolves them.
            'fix_versions' => ['nullable', 'array', 'max:20'],
            'fix_versions.*' => ['string', 'max:60'],
            'affects_versions' => ['nullable', 'array', 'max:20'],
            'affects_versions.*' => ['string', 'max:60'],
            'story_points' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            // Spec 7.5: not after the due date (IssueService checks it against the stored one too).
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'epic' => ['nullable', 'string', 'max:30'],
            'parent' => ['nullable', 'string', 'max:30'],
            'sprint' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'type.enum' => 'The type must be one of: '.implode(', ', IssueType::values()).'.',
            'priority.enum' => 'The priority must be one of: '.implode(', ', IssuePriority::values()).'.',
            'resolution.enum' => 'The resolution must be one of: '.implode(', ', Resolution::values()).'.',
            'due_date.date_format' => 'The due date must be a date like 2026-12-31.',
            'start_date.date_format' => 'The start date must be a date like 2026-12-31.',
        ];
    }
}
