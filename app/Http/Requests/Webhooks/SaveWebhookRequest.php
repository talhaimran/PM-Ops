<?php

namespace App\Http\Requests\Webhooks;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 7.14: the shape only. WebhookService::validated() checks the URL (7-R2), the event names and the filter (7-R8) and
 * answers with readable messages on `url`, `events` and `filter`. An edit sends only what it changes.
 */
class SaveWebhookRequest extends FormRequest
{
    /** Before anything is validated: a Member, a Viewer or an agent is refused whatever they send. */
    public function authorize(): bool
    {
        return $this->user()->can('manage', $this->route('project'));
    }

    public function rules(): array
    {
        return [
            'url' => ['sometimes', 'nullable', 'string'],
            'events' => ['sometimes', 'nullable', 'array'],
            'events.*' => ['string'],
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
