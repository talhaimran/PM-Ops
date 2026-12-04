<?php

namespace App\Http\Requests\Attachments;

use App\Enums\Entitlement;
use App\Services\CurrentWorkspace;
use App\Services\Entitlements;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 7.8: one file, optionally inline in a comment of the issue. 6-R4: with no max_file_mb entitlement, the server ceiling
 * turns a huge upload away before it is copied; with one, AttachmentService checks it on the cleaned bytes (PlanLimitReached,
 * so the plan-limit dialog shows), so nothing is capped here.
 */
class StoreAttachmentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', ...($this->hasPlanLimit() ? [] : ['max:'.((int) config('pm.attachment_max_mb') * 1024)])],
            'comment_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return ['file.max' => 'Files can be at most '.config('pm.attachment_max_mb').' MB.'];
    }

    private function hasPlanLimit(): bool
    {
        $current = app(CurrentWorkspace::class);

        return $current->id() && app(Entitlements::class)->get($current->get(), Entitlement::MaxFileMb) !== null;
    }
}
