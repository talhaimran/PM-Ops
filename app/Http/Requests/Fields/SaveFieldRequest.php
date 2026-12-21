<?php

namespace App\Http\Requests\Fields;

use App\Models\CustomField;
use App\Services\CurrentWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Settings → Fields (11-R2): the shape only; CustomFieldService checks names, options and limits. A create needs a name and a type. */
class SaveFieldRequest extends FormRequest
{
    /** Before rules(): a create needs the create right, an edit the update right on that field (a missing one is the service's 404). */
    public function authorize(): bool
    {
        $workspace = app(CurrentWorkspace::class)->get();
        if ($this->isMethod('post')) {
            return Gate::authorize('create', [CustomField::class, $workspace])->allowed();
        }
        $field = $workspace->customFields()->whereKey((int) $this->route('field'))->first();

        return ! $field || Gate::authorize('update', $field)->allowed();
    }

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
