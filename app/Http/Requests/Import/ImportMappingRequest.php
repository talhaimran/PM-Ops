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
            // 11-R17: `field:{key}` entries map a column to a custom field (the service checks the key).
            'mapping' => ['required', 'array', fn ($a, $value, $fail) => collect($value)->keys()->contains(fn ($k) => ! in_array($k, $fields, true) && ! preg_match('/^field:[A-Za-z0-9_]{1,40}\z/', (string) $k))
                && $fail('Map columns to the listed fields only.')],
            'mapping.*' => ['nullable', 'integer', 'min:0'],
            'mapping.title' => ['required', 'integer', 'min:0'],
            // Import only: the upload id the preview was made from (CsvImportService::import compares it).
            ...($this->routeIs('projects.import.store') ? ['upload' => ['required', 'string', 'max:64']] : []),
        ];
    }

    public function messages(): array
    {
        return ['mapping.title.required' => 'Choose the column that holds the title.', 'mapping.array' => 'Map columns to the listed fields only.'];
    }
}
