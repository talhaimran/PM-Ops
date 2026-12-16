<?php

namespace App\Http\Requests\Reports;

use App\Services\FilterService;
use App\Services\ReportService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

/** 10-R5, 10-R15: a report's parameters, shared by REST and MCP get_report. */
class ReportRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'sprint' => ['nullable', 'string', 'max:100'],
            'version' => ['nullable', 'string', 'max:100'],
            'epic' => ['nullable', 'string', 'max:30'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'measure' => ['nullable', 'in:estimate,count'],
            ...Arr::only(FilterService::rules(), ReportService::FILTERS),
            'labels' => FilterService::rules()['label'],
        ];
    }

    public function messages(): array
    {
        return [
            'from.date_format' => 'Dates look like 2026-12-31.',
            'to.date_format' => 'Dates look like 2026-12-31.',
            'to.after_or_equal' => 'to is on or after from.',
            'measure.in' => 'measure is estimate (sum of estimates in the project\'s unit) or count (number of issues).',
        ];
    }
}
