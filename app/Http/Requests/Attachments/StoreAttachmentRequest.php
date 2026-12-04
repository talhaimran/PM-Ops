<?php

namespace App\Http\Requests\Attachments;

use Illuminate\Foundation\Http\FormRequest;

/** Spec 7.8: one file, optionally inline in a comment of the issue. The server ceiling turns a huge upload away before it is copied. */
class StoreAttachmentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.((int) config('pm.attachment_max_mb') * 1024)],
            'comment_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return ['file.max' => 'Files can be at most '.config('pm.attachment_max_mb').' MB.'];
    }
}
