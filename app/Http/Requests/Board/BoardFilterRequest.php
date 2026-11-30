<?php

namespace App\Http\Requests\Board;

use App\Services\FilterService;
use Illuminate\Foundation\Http\FormRequest;

/** The filter model's fields as query params (spec 7.12, 4-R1); each bad value's message names the forms it takes. */
class BoardFilterRequest extends FormRequest
{
    public function rules(): array
    {
        return FilterService::rules();
    }
}
