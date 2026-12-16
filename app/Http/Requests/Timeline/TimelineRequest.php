<?php

namespace App\Http\Requests\Timeline;

use Illuminate\Foundation\Http\FormRequest;

/** 10-R12: the timeline's parameters, shared by the page, REST and MCP get_timeline. */
class TimelineRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'expand' => ['sometimes', 'array', 'max:50'],
            'expand.*' => ['string', 'max:30'],
        ];
    }

    public function messages(): array
    {
        return ['expand.max' => 'Expand at most 50 issues at once.'];
    }
}
