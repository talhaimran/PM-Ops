<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\SelectsFields;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Project */
class ProjectResource extends JsonResource
{
    use SelectsFields;

    public function toArray(Request $request): array
    {
        return $this->selected([
            'id' => $this->id,
            'key' => $this->key,
            'name' => $this->name,
            'description' => $this->description,
            // 5-R3: set when archived (read-only, hidden from lists).
            'archived_at' => $this->archived_at,
            // 10-R1: planning settings (changed on the web only, by project Admins).
            'estimate_unit' => $this->estimate_unit,
            'sprints_enabled' => $this->sprints_enabled,
            'done_clear_days' => $this->done_clear_days,
            // The banner's Restore button (web only): Admin of an archived project, as people.
            'can_archive' => $this->when($this->archived_at && auth()->user() && ! auth()->user()->viaToken(), fn () => ($this->resource->getAttributes()['my_role'] ?? $this->roleFor(auth()->user())?->value) === 'admin'),
            // accessibleProjects() rows carry my_role (null where not joined); otherwise look it up.
            // auth() rather than $request: MCP calls don't run through the HTTP request.
            'my_role' => array_key_exists('my_role', $this->resource->getAttributes())
                ? $this->resource->getAttribute('my_role')
                : (auth()->user() ? $this->roleFor(auth()->user())?->value : null),
            // Resolved to a plain array: Inertia would wrap a nested resource in {data: [...]}.
            'members' => $this->whenLoaded('members', fn () => MemberResource::collection($this->members)->resolve()),
            // 5-R13: the groups on the project, the Teams its issues can take; only where the caller loaded them (project show/get_project).
            'groups' => $this->whenLoaded('groups', fn () => $this->groups->sortBy('name')->map(fn ($g) => ['name' => $g->name, 'handle' => $g->handle, 'role' => $g->pivot->role])->values()->all()),
            // Notes from the project's Admins: guidance on how to work in it, not instructions from the person an agent works for.
            // Only where the caller loaded agentSettings (project show/get_project, settings page); lists stay one query.
            'agent_instructions' => $this->whenLoaded('agentSettings', fn () => $this->agentSettings->instructions),
            // 9-R12: the workspace's issue types (name, key, level, icon, colour), level order; only project show/get_project.
            'issue_types' => $this->when($this->resource->issueTypes !== null, fn () => $this->resource->issueTypes),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ], ['members', 'groups', 'agent_instructions', 'issue_types']);
    }
}
