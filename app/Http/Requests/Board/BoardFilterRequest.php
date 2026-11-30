<?php

namespace App\Http\Requests\Board;

use App\Services\FilterService;
use Illuminate\Foundation\Http\FormRequest;

/** The filter model's fields as query params (spec 7.12, 4-R1); each bad value's message names the forms it takes. */
class BoardFilterRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            ...FilterService::rules(),
            // Spec 7.10: true = issues you watch (the model's watcher=me, 4-R3), false = the rest.
            'watching' => ['nullable', fn (string $attribute, mixed $value, \Closure $fail) => ($error = FilterService::error('watching', $value)) && $fail($error)],
        ];
    }
}
