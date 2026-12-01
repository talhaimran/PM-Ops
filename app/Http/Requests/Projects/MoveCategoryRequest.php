<?php

namespace App\Http\Requests\Projects;

use Illuminate\Foundation\Http\FormRequest;

class MoveCategoryRequest extends FormRequest
{
    public function rules(): array
    {
        return ['direction' => ['required', 'in:up,down']];
    }
}
