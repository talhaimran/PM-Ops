<?php

namespace App\Http\Resources;

use App\Models\Webhook;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A webhook on the settings page (7-R20). Never the secret (7-R9): only that one is set and when it was last rotated,
 * which the controller reads from the audit log and sets as `rotated_at`.
 *
 * @mixin Webhook
 */
class WebhookResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // The edit form needs the full URL (its query may carry the receiver's token); the list shows shown_url.
            'url' => $this->url,
            'shown_url' => $this->shownUrl(),
            'events' => $this->events,
            'filter' => (object) ($this->filter ?? []),
            'filter_name' => $this->filter_name,
            'active' => $this->active,
            'disabled_reason' => $this->disabled_reason,
            'failure_count' => $this->failure_count,
            'rotated_at' => $this->getAttribute('rotated_at'),
        ];
    }
}
