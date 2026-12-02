<?php

namespace App\Http\Requests\Workspaces;

use App\Services\BulkEditService;
use Illuminate\Foundation\Http\FormRequest;

/** 5-R16: `to` takes a deactivated person's open issues; applying sends the previewed `items` (key, version), as bulk edit does. */
class ReassignIssuesRequest extends FormRequest
{
    public function rules(): array
    {
        $apply = $this->routeIs('settings.members.reassign') ? [
            'items' => ['required', 'array', 'min:1', 'max:'.BulkEditService::limit()],
            'items.*' => ['array'],
            'items.*.key' => ['required', 'string', 'regex:/^[A-Za-z][A-Za-z0-9]{1,9}-[1-9]\d*$/'],
            'items.*.version' => ['required', 'integer', 'min:1'],
        ] : [];

        return ['to' => ['required', 'string', 'max:255'], ...$apply];
    }
}
