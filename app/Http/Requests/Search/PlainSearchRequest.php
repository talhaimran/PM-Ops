<?php

namespace App\Http\Requests\Search;

use Illuminate\Foundation\Http\FormRequest;

/** 4-R20: the words to turn into a filter. */
class PlainSearchRequest extends FormRequest
{
    public function rules(): array
    {
        return ['text' => ['required', 'string', 'max:300']];
    }
}
