<?php

namespace App\Http\Requests\Projects;

use Illuminate\Foundation\Http\FormRequest;

/** 10-R1: a project's planning settings (web only, project Admins who are people). */
class UpdatePlanningRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'estimate_unit' => ['sometimes', 'required', 'in:points,hours'],
            'sprints_enabled' => ['sometimes', 'required', 'boolean'],
            'done_clear_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:90'],
        ];
    }

    public function messages(): array
    {
        return [
            'estimate_unit.in' => 'Estimate in points or hours.',
            'done_clear_days.min' => 'Clear Done issues after 1 to 90 days.',
            'done_clear_days.max' => 'Clear Done issues after 1 to 90 days.',
        ];
    }
}
