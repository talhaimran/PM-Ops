<?php

namespace App\Http\Requests\Fields;

use Illuminate\Foundation\Http\FormRequest;

/** A type's description template (11-R19): Markdown, at most 5,000 characters, refused at the edge before it is trimmed; blank clears it. */
class TypeTemplateRequest extends FormRequest
{
    public function rules(): array
    {
        return ['description_template' => ['nullable', 'string', 'max:5000']];
    }
}
