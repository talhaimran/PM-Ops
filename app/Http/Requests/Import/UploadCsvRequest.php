<?php

namespace App\Http\Requests\Import;

use Illuminate\Foundation\Http\FormRequest;

/** 5-R17: the CSV import's upload, checked before it is read (CsvImportService::read checks the encoding and rows). */
class UploadCsvRequest extends FormRequest
{
    public function rules(): array
    {
        return ['file' => ['required', 'file', 'extensions:csv', 'mimetypes:text/*,application/csv', 'max:'.(int) config('pm.import_kb')]];
    }

    public function messages(): array
    {
        $mb = round(config('pm.import_kb') / 1024, 1);
        $limits = "An import takes at most {$mb} MB and ".number_format(config('pm.import_rows')).' rows.';

        return [
            'file.extensions' => 'Choose a .csv file.',
            // Binary content (a spreadsheet renamed .csv, UTF-16 text) is sniffed as something other than text.
            'file.mimetypes' => 'Save the file as CSV UTF-8 and upload it again.',
            'file.max' => "The file is over {$mb} MB. {$limits}",
            'file.uploaded' => "The file could not be uploaded. {$limits}",
        ];
    }
}
