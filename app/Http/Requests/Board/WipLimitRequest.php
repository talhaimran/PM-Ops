<?php

namespace App\Http\Requests\Board;

use Illuminate\Foundation\Http\FormRequest;

/** 10-R10: a column's WIP limit (web only, project Admins who are people); empty clears it. */
class WipLimitRequest extends FormRequest
{
    public function rules(): array
    {
        return ['limit' => ['present', 'nullable', 'integer', 'min:1', 'max:999']];
    }

    public function messages(): array
    {
        $message = 'A WIP limit is 1 to 999 issues. Leave it empty for none.';

        return ['limit.integer' => $message, 'limit.min' => $message, 'limit.max' => $message];
    }
}
