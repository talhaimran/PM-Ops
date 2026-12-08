<?php

namespace App\Http\Resources;

use App\Models\InboxItem;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An inbox line (spec 7.10). Needs issue.project, actor and agent.owner loaded, and summary_keys set (NotificationService::annotate, done by inbox()). Agents show as "{Owner}'s agent" (spec 5.1).
 *
 * @mixin InboxItem
 */
class InboxItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event,
            'text' => NotificationService::describe($this->resource),
            'issue' => $this->issue?->key,
            // Items with no issue that still lead somewhere: a webhook that was turned off links to its project's webhooks (7-R10).
            'link' => $this->event === 'webhook_disabled' ? route('projects.webhooks.index', collect($this->changes)->last()['project'], false) : null,
            'agent' => $this->agent ? ['name' => $this->agent->name, 'owner' => $this->agent->owner?->name ?? ''] : null,
            'actor' => $this->actor?->only(['name', 'email']),
            // The keys a daily summary names.
            'keys' => $this->event === 'agent_summary' ? array_slice($this->summary_keys ?? [], 0, NotificationService::SUMMARY_KEYS) : [],
            // A summary counts only what its reader can still see; the stored count may include lost issues.
            'count' => $this->event === 'agent_summary' ? count($this->summary_keys ?? []) : $this->count,
            'read' => $this->read_at !== null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
