<?php

namespace App\Http\Requests\Versions;

use App\Enums\VersionStatus;
use Illuminate\Validation\Rule;

class UpdateVersionRequest extends StoreVersionRequest
{
    public function rules(): array
    {
        // status: archive or restore, or unrelease; VersionService refuses released (only the Release action sets it).
        return [...parent::rules(), 'name' => ['sometimes', 'required', 'string', 'max:60', 'not_regex:/[,\/]/'], 'status' => ['sometimes', Rule::enum(VersionStatus::class)]];
    }

    public function messages(): array
    {
        return [...parent::messages(), 'status.enum' => 'The status must be one of: '.implode(', ', array_column(VersionStatus::cases(), 'value')).'.'];
    }
}
