<?php

namespace App\Http\Requests\Fields;

use Illuminate\Foundation\Http\FormRequest;

/** Settings → Fields (11-R2): the shape only; CustomFieldService checks names, options and limits. A create needs a name and a type. */
class SaveFieldRequest extends FormRequest
{
    public function rules(): array
    {
        $presence = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'max:40'],
            'type' => [$presence, 'string', 'max:12'],
            'options' => ['sometimes', 'nullable', 'array', 'max:100'],
            'help' => ['sometimes', 'nullable', 'string', 'max:500'],
            // field_similar (11-R2): the person saw the warning and went ahead.
            'confirm' => ['sometimes', 'boolean'],
        ];
    }
}
