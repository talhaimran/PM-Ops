<?php

namespace App\Http\Requests\Workspaces;

use Illuminate\Foundation\Http\FormRequest;

/** 6-D4: PNG, JPEG or WebP up to 1 MB, judged by the file's bytes. */
class UploadLogoRequest extends FormRequest
{
    public function rules(): array
    {
        return ['logo' => ['required', 'file', 'max:1024', 'mimetypes:image/png,image/jpeg,image/webp']];
    }

    public function messages(): array
    {
        return ['logo.max' => 'The logo can be at most 1 MB.', 'logo.mimetypes' => 'The logo must be a PNG, JPEG or WebP image.'];
    }
}
