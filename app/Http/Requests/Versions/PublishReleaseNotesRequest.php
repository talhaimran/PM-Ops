<?php

namespace App\Http\Requests\Versions;

use App\Services\ReleaseNotesService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class PublishReleaseNotesRequest extends FormRequest
{
    public function rules(): array
    {
        return ['notes' => ['required', 'string', 'max:'.ReleaseNotesService::MAX_NOTES, function (string $attribute, mixed $value, Closure $fail) {
            // The column is TEXT (65,535 bytes): 20,000 characters of emoji or CJK would not fit.
            if (is_string($value) && strlen($value) > 65_535) {
                $fail('These notes are too long to store. Shorten them.');
            }
        }]];
    }

    public function messages(): array
    {
        return ['notes.required' => 'Write the notes first.', 'notes.max' => 'Release notes are at most 20,000 characters.'];
    }
}
