<?php

namespace App\Http\Requests\Import;

use App\Services\CsvImportService;
use Illuminate\Foundation\Http\FormRequest;

/** 5-R17: field => column index (0-based) of the uploaded file; title is required, other fields may be left out or null. Import also sends `upload`. */
class ImportMappingRequest extends FormRequest
{
    public function rules(): array
    {
        $fields = array_keys(CsvImportService::FIELDS);

        return [
            'mapping' => ['required', 'array:'.implode(',', $fields)],
            'mapping.title' => ['required', 'integer', 'min:0'],
            ...collect($fields)->reject(fn ($f) => $f === 'title')->mapWithKeys(fn ($f) => ["mapping.{$f}" => ['nullable', 'integer', 'min:0']])->all(),
            // Import only: the upload id the preview was made from (CsvImportService::import compares it).
            ...($this->routeIs('projects.import.store') ? ['upload' => ['required', 'string', 'max:64']] : []),
        ];
    }

    public function messages(): array
    {
        return ['mapping.title.required' => 'Choose the column that holds the title.', 'mapping.array' => 'Map columns to the listed fields only.'];
    }
}
