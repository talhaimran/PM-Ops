<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\SelectsFields;
use App\Models\Agent;
use App\Models\Issue;
use App\Models\User;
use App\Services\FieldValueService;
use App\Services\LinkService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Collection;

/** @mixin Issue */
class IssueResource extends JsonResource
{
    use SelectsFields;

    public function toArray(Request $request): array
    {
        $projectKey = $this->project->key;
        // This project's key for its own issues; only a parent or child elsewhere (an Initiative's) needs its project loaded.
        $link = fn (?Issue $i) => $i ? ['key' => ($i->project_id === $this->project_id ? $projectKey : $i->project->key)."-{$i->number}", 'title' => $i->title] : null;
        $child = fn (Issue $i) => [...$link($i), 'type' => $i->issueType->name, 'status' => $i->status->name, 'category' => $i->status->category->value, 'status_color' => $i->status->color];
        // 9-R7: an Initiative may sit in another project; it is shown only to a reader who can see that project (Review Focus 1).
        // Lists decide it for the whole page in collection(); a single issue asks here.
        $parent = $this->parent && ($this->parent->project_id === $this->project_id
            || ($this->resource->parentVisible ?? self::visibleProjectIds([$this->parent->project_id])->isNotEmpty())) ? $this->parent : null;

        // Nested collections are resolved to plain arrays: Inertia would wrap nested resources in {data: …}.
        return $this->selected([
            'id' => $this->id,
            'key' => "{$projectKey}-{$this->number}",
            // Spec 7.11: what every edit sends back; `fields` never drops it.
            'version' => $this->version,
            'project' => $projectKey,
            'title' => $this->title,
            'description' => $this->description,
            // 9-D2: the type's name (renamed and custom types have no lowercase key).
            'type' => $this->issueType->name,
            'priority' => $this->priority->value,
            'status' => $this->status->name,
            'category' => $this->status->category->value,
            // Null = the category's colour (spec 7.4).
            'status_color' => $this->status->color,
            'resolution' => $this->resolution?->value,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'assignee' => self::user($this->assignee),
            // 5-D4: the Team, a group on the project.
            'group' => $this->group ? ['name' => $this->group->name, 'handle' => $this->group->handle] : null,
            'reporter' => self::user($this->reporter),
            'labels' => $this->labels->pluck('name')->all(),
            'fix_versions' => $this->fixVersions->pluck('name')->all(),
            'affects_versions' => $this->affectsVersions->pluck('name')->all(),
            // 10-R2: the estimate in the project's unit, plus both stored values.
            'estimate' => $this->resource->estimate(),
            'estimate_unit' => $this->project->estimate_unit,
            'story_points' => $this->story_points,
            'estimate_hours' => $this->estimate_hours,
            'due_date' => $this->due_date?->format('Y-m-d'),
            'start_date' => $this->start_date?->format('Y-m-d'),
            // 9-D2: the nearest epic above, in this project.
            'epic' => $link($this->resource->nearestEpic()),
            'parent' => $link($parent),
            'sprint' => $this->sprint ? ['id' => $this->sprint->id, 'name' => $this->sprint->name, 'state' => $this->sprint->state->value] : null,
            // 11-R10: the live fields on its type that have a value, by key; always an object. Lists load them in collection(), some only the chosen columns'.
            'custom_fields' => (object) app(FieldValueService::class)->present($this->resource, asLoaded: true),
            // Spec 7.5: an unresolved blocker the viewer can see; set on lists (Issue::withBlocked) and the single issue.
            'blocked' => $this->when(array_key_exists('blocked', $this->resource->getAttributes()), fn () => (bool) $this->resource->getAttributes()['blocked']),
            // Spec 5.1: the Focus group on My issues rows (null for done ones); only there.
            'focus' => $this->when(array_key_exists('focus', $this->resource->getAttributes()), fn () => $this->resource->getAttributes()['focus']),
            // Spec 7.10: who watches; only on the single issue (IssueService::loadFull).
            'watchers_count' => $this->when(array_key_exists('watchers_count', $this->resource->getAttributes()), fn () => $this->resource->getAttributes()['watchers_count']),
            'watching' => $this->when(array_key_exists('watching', $this->resource->getAttributes()), fn () => $this->resource->getAttributes()['watching']),
            'watchers' => $this->when(array_key_exists('watchers', $this->resource->getAttributes()), fn () => $this->resource->getAttributes()['watchers']),
            // Grouped by type name as read from this issue ("is blocked by"); only on the single issue (IssueService::loadFull).
            'links' => $this->when($this->resource->links !== null, fn () => (object) $this->resource->links),
            // Spec 7.5: a successor starting before its predecessor's due date, on both issues; only on the single issue (IssueService::loadFull).
            'schedule_warning' => $this->when($this->resource->links !== null, fn () => $this->resource->scheduleWarning),
            // 2-R6: "ask" saved the due date and moved nothing; these are the dates that would apply (send shift_successors: true).
            'proposed_shifts' => $this->when($this->resource->proposedShifts !== null, fn () => $this->resource->proposedShifts),
            'warning' => $this->when($this->resource->proposedShifts !== null, fn () => LinkService::shiftWarning($this->resource, $this->resource->proposedShifts)),
            // 7-R19: the PR badge's state on lists (Issue::withPr); the full links only on the single issue (IssueService::loadFull).
            'pr' => $this->when(array_key_exists('pr', $this->resource->getAttributes()), fn () => $this->resource->getAttributes()['pr']),
            'dev_links' => $this->when($this->resource->devLinks !== null, fn () => $this->resource->devLinks),
            // 9-D2: both old names are the children the reader can see (IssueService::loadFull).
            'subtasks' => $this->whenLoaded('children', fn () => $this->children->map($child)->all()),
            'epic_issues' => $this->whenLoaded('children', fn () => $this->children->map($child)->all()),
            // 9-R12: the hierarchy's own names, only on the single issue (IssueService::loadFull): visible children by project, then rank,
            // visible ancestors top-down (a hidden one ends the list) and the rollup over the visible children (9-R11).
            'children' => $this->whenLoaded('children', fn () => $this->children->map($child)->all()),
            // At most 100 children are listed; true when more exist (get_issue_tree reads them all).
            'children_truncated' => $this->whenLoaded('children', fn () => $this->resource->childrenTruncated),
            'ancestors' => $this->when($this->resource->ancestors !== null, fn () => $this->resource->ancestors),
            'rollup' => $this->when($this->resource->rollup !== null, fn () => $this->resource->rollup),
            'comments' => $this->whenLoaded('comments', fn () => CommentResource::collection($this->comments)->resolve()),
            // Spec 7.8 (6-R15): non-deleted files, oldest first; only on the single issue (IssueService::loadFull).
            'attachments' => $this->whenLoaded('attachments', fn () => AttachmentResource::collection($this->attachments)->resolve()),
            'pending_approvals' => $this->whenLoaded('pendingApprovals', fn () => ApprovalRequestResource::collection($this->pendingApprovals)->resolve()),
            // 3-R9: what the writer should know after a save (a mention of someone who isn't a member); only when there is something.
            'warnings' => $this->when($this->resource->warnings !== [], fn () => $this->resource->warnings),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ]);
    }

    /** A page of issues: their parents in other projects are checked in one query (seeParents), not one per issue; their field values load together. */
    public static function collection($resource): AnonymousResourceCollection
    {
        self::seeParents($resource instanceof AbstractPaginator ? $resource->items() : $resource);
        app(FieldValueService::class)->loadFor($resource instanceof AbstractPaginator ? $resource->items() : $resource);

        return parent::collection($resource);
    }

    /** Sets parentVisible on each of $issues whose loaded parent is in another project, in one query. */
    public static function seeParents(iterable $issues): void
    {
        $issues = collect($issues)->filter(fn ($i) => $i instanceof Issue && $i->relationLoaded('parent') && $i->parent && $i->parent->project_id !== $i->project_id);
        $visible = $issues->isEmpty() ? collect() : self::visibleProjectIds($issues->map(fn ($i) => $i->parent->project_id)->unique()->values()->all())->flip();
        $issues->each(fn (Issue $i) => $i->parentVisible = $visible->has($i->parent->project_id));
    }

    /** Which of $projectIds the reader (auth()->user(): MCP has no HTTP request user) can see, through accessibleProjects(). */
    private static function visibleProjectIds(array $projectIds): Collection
    {
        return ($reader = auth()->user()) ? $reader->accessibleProjects()->whereIn('projects.id', $projectIds)->pluck('projects.id') : collect();
    }

    /** @return array{id: int, name: string, email: string}|null */
    /** {name, owner} of the agent that acted, for the agent label; null for a person or when not loaded (load agent.owner). */
    public static function agent(?Agent $agent): ?array
    {
        return $agent ? ['name' => $agent->name, 'owner' => $agent->owner->name] : null;
    }

    public static function user(?User $user): ?array
    {
        return $user ? ['id' => $user->id, 'name' => $user->name, 'email' => $user->email] : null;
    }
}
