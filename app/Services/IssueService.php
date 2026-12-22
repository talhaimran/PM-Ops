<?php

namespace App\Services;

use App\Enums\DateShift;
use App\Enums\FieldType;
use App\Enums\IssuePriority;
use App\Enums\LinkType;
use App\Enums\Resolution;
use App\Enums\SprintState;
use App\Enums\StatusCategory;
use App\Exceptions\EditConflict;
use App\Exceptions\PlanLimitReached;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\Column;
use App\Models\ColumnWipLimit;
use App\Models\DevLink;
use App\Models\Group;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\IssueType;
use App\Models\Project;
use App\Models\Status;
use App\Models\User;
use App\Models\Workspace;
use App\Policies\ProjectPolicy;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class IssueService
{
    /** Relations needed to render an issue (IssueResource) and its activity diff. */
    public const DISPLAY = ['project', 'status', 'assignee', 'group', 'reporter', 'parent.project', 'parent.parent', 'labels', 'sprint', 'fixVersions', 'affectsVersions', 'issueType'];

    public function __construct(
        private ProjectService $projects,
        private ActivityLogger $activity,
        private RankService $ranks,
        private ApprovalService $approvals,
        private StatusService $statuses,
        private HistoryRecorder $history,
        private LinkService $links,
        private WatcherService $watchers,
        private MentionService $mentions,
        private FilterService $filters,
        private AttachmentService $attachments,
        private Entitlements $entitlements,
        private VersionService $versions,
        private IssueTypeService $types,
        private IssueTreeService $tree,
        private FieldValueService $fieldValues,
    ) {}

    /**
     * Create an issue. $into is the status when $data names none, already read (clone). $data uses the shared input shape: status = status name, assignee = email,
     * labels = names, parent = an issue key (`epic` too, for a level 1 key: 9-D2).
     */
    public function create(Project $project, User $actor, array $data, ?Issue $clonedFrom = null, int $attached = 0, ?Status $into = null): Issue
    {
        return DB::transaction(function () use ($project, $actor, $data, $clonedFrom, $attached, $into) {
            // The project row first (as moves and column changes do), so the status read below can't race a column delete,
            // and checked under it: an archive committed since the policy check is seen (5-R2).
            $row = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            ProjectPolicy::ensureWritable($row);
            // Then the workspace row (shared), checked too, before any type or field row resolveInput share-locks.
            EnsureWorkspaceWritable::lockShared($row->workspace_id);
            // A clone copies what the original has, so an archived version is kept as it is on an Undo.
            [$attributes, $labelIds, $status, $versionIds, $values] = $this->resolveInput($project, $actor, $data, null, restoring: (bool) $clonedFrom, cloneOf: $clonedFrom?->key);
            $this->checkDates($attributes, null);

            // A-L6: an agent can't skip the approval by creating the issue in Done, even when Done is the default (first) status.
            $status ??= $into ?? $project->statuses()->first();
            if ($this->approvals->needsApproval(new Issue, $status, $actor->agent())) {
                throw ValidationException::withMessages([
                    'status' => "Agents can't create issues in {$status->name}. Create it in another status, then move it; a person approves the move.",
                ]);
            }

            [$resolution, $original] = $this->resolution($project, null, $status, $data, $actor);
            $issue = Issue::create([
                'priority' => IssuePriority::Medium,
                'status_id' => $status->id,
                ...$attributes,
                ...$resolution,
                'project_id' => $project->id,
                'number' => $this->nextNumber($project),
                'rank' => $this->ranks->bottom($project),
                'reporter_id' => $actor->id,
            ]);
            $issue->labels()->sync($labelIds ?? []);
            $this->syncVersions($issue, $versionIds, $actor);
            $this->fieldValues->write($issue, $values);
            if ($issue->parent_id) {
                $this->history->scopeChanged($issue, 'parent', [$issue->parent_id], [], $actor);
            }
            $issue->setRelation('project', $project);
            $this->activity->log($issue, $actor, 'created', match (true) {
                (bool) $original => ['duplicate_of' => ['from' => null, 'to' => $original->key]],
                (bool) $clonedFrom => ['cloned_from' => ['from' => null, 'to' => $clonedFrom->key], ...($attached ? ['attachments' => ['from' => null, 'to' => $attached]] : [])],
                default => null,
            });
            $this->linkDuplicate($issue, $original, $actor);
            $issue->load(array_slice(self::DISPLAY, 1));
            $this->watchers->autoWatch($issue, $actor);
            if ($issue->assignee) {
                $this->watchers->autoWatch($issue, $issue->assignee);
            }
            $this->history->statusChanged($issue, null, $issue->status, $actor, $issue->resolution);
            $this->history->sprintChanged($issue, null, $issue->sprint, $actor, null);
            $this->history->estimateChanged($issue, null, $issue->story_points, $actor, 'points');
            $this->history->estimateChanged($issue, null, $issue->estimate_hours, $actor, 'hours');
            $issue->warnings = isset($data['description']) && ! $clonedFrom ? $this->mentions->sync($issue, null, null, $data['description'], $actor) : [];

            return $issue;
        });
    }

    /**
     * Spec 7.9 (2-R7): a copy of $issue in its project: title, description, type, labels and story points, in the first To Do
     * status, unassigned, with no sprint, parent or dates, linked "copy clones original". $subtasks clones its direct children
     * in the same project under it by the same rules (9-R14); $links copies the blocks, precedes and relates to links whose other end $actor can see (2-D2),
     * through LinkService::link so its checks and activity apply. $attachments copies the live files of the issue (and of each
     * cloned sub-task) as new files and rows (6-R16). All in one transaction: a failure leaves nothing behind (the copied
     * files are deleted).
     * shortcut: a child's own links and children are not copied; add them when asked. A level −1 issue cloned alone stays
     * under its parent (9-R14): it needs one.
     */
    public function clone(Issue $issue, User $actor, bool $subtasks = false, bool $links = false, bool $attachments = false): Issue
    {
        // A bounded unit (owner review): a fast refusal counted before any lock or write, then the clone itself reads at most
        // limit + 1 of each inside its transaction and refuses (rolling back) if more arrived meanwhile, so the work under the
        // project row and the workspace link lock never exceeds the cap. pm.clone_limit (PM_CLONE_LIMIT) caps each option.
        ProjectPolicy::ensureWritable($issue->loadMissing('project')->project);
        $limit = (int) config('pm.clone_limit');
        $tooMany = fn (string $option, int|string $count) => ValidationException::withMessages([$option => match ($option) {
            'subtasks' => "{$issue->key} has {$count} sub-tasks; a clone copies at most {$limit}. Clone it without sub-tasks.",
            'attachments' => "{$issue->key} has {$count} attachments; a clone copies at most {$limit}. Clone it without attachments.",
            default => "{$issue->key} has {$count} links to copy; a clone copies at most {$limit}. Clone it without links.",
        }]);
        $children = fn () => Issue::where('parent_id', $issue->id)->where('project_id', $issue->project_id);
        if ($subtasks && ($count = $children()->count()) > $limit) {
            throw $tooMany('subtasks', $count);
        }
        if ($links && ($count = $this->copyableLinks($issue, $actor)->count()) > $limit) {
            throw $tooMany('links', $count);
        }

        // Files first, outside every lock (6-R16): new uuid paths next to the originals; the transaction below adds the rows.
        $files = [];
        $sources = fn () => $subtasks ? $children()->orderBy('number')->limit($limit + 1)->pluck('id')->prepend($issue->id) : collect([$issue->id]);
        if ($attachments) {
            if (($count = Attachment::whereIn('issue_id', $sources())->count()) > $limit) {
                throw $tooMany('attachments', $count);
            }
            $files = $this->attachments->copyFiles(Attachment::whereIn('issue_id', $sources())->orderBy('id')->limit($limit + 1)->get());
        }

        // The issues at both ends of the links to copy, by id, with their projects: read before the transaction, locked first in it.
        $ends = fn () => $links ? $this->copyableLinks($issue, $actor)->with(['source', 'target'])->orderBy('id')->limit($limit + 1)->get()
            ->flatMap(fn (IssueLink $l) => [$l->source, $l->target])->pluck('project_id', 'id') : collect();
        $run = fn (Collection $ends) => DB::transaction(function () use ($issue, $actor, $subtasks, $links, $attachments, $limit, $tooMany, $files, $children, $ends) {
            if ($files || $links) {
                // Everything LinkService::link and the attachment limit lock below, up front in lock order: the project rows by
                // id (its own FOR UPDATE, as create() takes it), the workspace row, the linked issues by id. Taken later they
                // would come after the workspace and issue rows, a deadlock with a status merge or a delete in a linked project.
                // The workspace row also comes before create() share-locks type and field rows (step 11 lock order).
                foreach ($ends->values()->push($issue->project_id)->unique()->sort() as $id) {
                    Project::whereKey($id)->when($id === $issue->project_id, fn ($q) => $q->lockForUpdate(), fn ($q) => $q->sharedLock())->first();
                }
                $files ? Workspace::whereKey($issue->project->workspace_id)->lockForUpdate()->first() : EnsureWorkspaceWritable::lockShared($issue->project->workspace_id);
                Issue::withTrashed()->whereKey($ends->keys())->orderBy('id')->sharedLock()->get(['id']);
            }
            // Own copy of each child's labels, loaded once.
            $subs = $subtasks ? $children()->with(['labels', 'fixVersions', 'affectsVersions'])->orderBy('number')->limit($limit + 1)->get() : collect();
            $copies = $links ? $this->copyableLinks($issue, $actor)->with(['source.project', 'target.project'])->orderBy('id')->limit($limit + 1)->get() : collect();
            foreach (['subtasks' => $subs, 'links' => $copies] as $option => $rows) {
                if ($rows->count() > $limit) {
                    throw $tooMany($option, "more than {$limit}");
                }
            }

            // Read again under the locks: a link to a project archived since is left out, one to an issue not locked above is a retry.
            $copies->contains(fn (IssueLink $l) => ! $ends->has([$l->source_issue_id, $l->target_issue_id]))
                && throw ValidationException::withMessages(['links' => "Links on {$issue->key} changed while cloning. Try again."])->status(409);

            // Read again under the transaction: files added since the copy are a retry, ones deleted since are left out.
            $rows = $attachments ? Attachment::whereIn('issue_id', [$issue->id, ...$subs->pluck('id')])->orderBy('id')->limit($limit + 1)->get() : collect();
            if ($rows->count() > $limit) {
                throw $tooMany('attachments', "more than {$limit}");
            }
            $rows->pluck('id')->diff(array_keys($files))->isNotEmpty()
                && throw ValidationException::withMessages(['attachments' => "Attachments on {$issue->key} changed while cloning. Try again."])->status(409);
            $byIssue = $rows->groupBy('issue_id');

            // 9-R14: a level −1 issue cloned alone stays under the same parent (it needs one).
            $parent = $issue->issueType->level < 0 && $issue->parent ? "{$issue->project->key}-{$issue->parent->number}" : null;
            // Read once for the original and its sub-tasks: the To Do status, their values and their types' fields.
            $statuses = $issue->project->statuses()->get();
            $todo = $statuses->first(fn (Status $s) => $s->category === StatusCategory::ToDo) ?? $statuses->first();
            $all = EloquentCollection::make([$issue, ...$subs]);
            $this->fieldValues->loadFor($all);
            $all->loadMissing('issueType.fields.field');
            $made = [$this->copy($issue, $actor, $todo, $parent, $byIssue->get($issue->id, collect()))];
            $clone = $made[0][1];
            foreach ($subs as $sub) {
                $made[] = $this->copy($sub->setRelation('project', $issue->project), $actor, $todo, $clone->key, $byIssue->get($sub->id, collect()));
            }
            $used = [];
            if ($rows->isNotEmpty()) {
                // Lock sequence: the project row (create), then the workspace row here, then the other issues the links lock.
                // Before the link copies, so no issue row of another project is held while waiting for the workspace row
                // (a status merge there takes project, workspace, issue).
                $workspace = Workspace::findOrFail($issue->project->workspace_id);
                $this->entitlements->locked($workspace, function () use ($workspace, $rows, $made, $byIssue, $actor, $files, &$used) {
                    $this->attachments->ensureRoom($workspace, (int) $rows->sum('size'));
                    foreach ($made as [$from, $copy]) {
                        $used += $this->attachments->copy($byIssue->get($from->id, collect()), $copy, $actor, $files);
                    }
                });
            }

            $copies->each(fn (IssueLink $l) => $l->source_issue_id === $issue->id
                ? $this->links->link($clone, $l->type->value, $l->target, $actor)
                : $this->links->link($l->source, $l->type->value, $clone, $actor));

            return [$clone, $used];
        });

        // The named lock first, before any transaction or row lock (a date shift takes it, then project rows; waiting for it
        // while holding a row would stall that shift). It is re-entrant, so each link() inside takes and releases it again.
        try {
            [$clone, $used] = $links ? $this->links->withLinkLock($issue, fn () => $run($ends())) : $run($ends());
        } catch (Throwable $e) {
            $this->attachments->discard($files);
            // locked() logged the refusal inside the transaction that just rolled back.
            $e instanceof PlanLimitReached && $this->entitlements->logReached(Workspace::findOrFail($issue->project->workspace_id), $e);

            throw $e;
        }
        // Copied for a file that was deleted before the transaction read it again.
        $this->attachments->discard(array_diff_key($files, $used));

        return $clone;
    }

    /** @return array{0: Issue, 1: Issue} the original and its copy */
    private function copy(Issue $from, User $actor, ?Status $todo, ?string $parent = null, Collection $attached = new Collection): array
    {
        $copy = $this->create($from->project, $actor, [
            'title' => $from->title, 'description' => $from->description, 'type' => $from->issueType->name, 'story_points' => $from->story_points, 'estimate_hours' => $from->estimate_hours,
            'labels' => $from->labels->pluck('name')->all(),
            'fix_versions' => $from->fixVersions->pluck('name')->all(), 'affects_versions' => $from->affectsVersions->pluck('name')->all(),
            // 11-R17: the live fields of its type, empty ones too (so no default fills what the original left empty).
            'custom_fields' => $this->fieldValues->input($from, onType: true),
            ...($parent ? ['parent' => $parent] : []),
        ], clonedFrom: $from, attached: $attached->count(), into: $todo);
        $this->links->link($copy, LinkType::Clones->value, $from, $actor);

        return [$from, $copy];
    }

    /** The original's blocks, precedes and relates-to links whose other end the actor can see (2-D2). */
    private function copyableLinks(Issue $issue, User $actor): Builder
    {
        // A link to an issue in an archived project can't be made (5-R2), so a clone doesn't copy it.
        $other = fn ($q) => $q->visibleTo($actor)->whereHas('project', fn ($p) => $p->active());

        return IssueLink::whereIn('type', [LinkType::Blocks, LinkType::Precedes, LinkType::RelatesTo])
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('source_issue_id', $issue->id)->whereHas('target', $other))
                ->orWhere(fn ($q) => $q->where('target_issue_id', $issue->id)->whereHas('source', $other)));
    }

    /**
     * $action is 'updated', 'undid' when the web UI's Undo sends a change back, 'overwrote' when the web conflict
     * dialog saves over someone else's change, or 'approved' for an approved request.
     * $data['version'] (spec 7.11), when given, must be the issue's current version or nothing is saved (EditConflict);
     * moves leave it out (1-D3). Any change bumps the version (1-D4).
     * An agent's move to Done is held instead (A2): the other fields still change (A-L7) and $issue->heldApproval
     * holds the request; $data['reason'] (A-L5) goes on it.
     * 2-D4: entering an In Progress-category status while blocked (or before a predecessor is resolved) needs
     * $data['confirm']; without it nothing is saved and the 422 says why. Only a person's or agent's own change asks:
     * an Undo, an overwrite or an approval puts back or applies what was already decided.
     */
    public function update(Issue $issue, User $actor, array $data, string $action = 'updated'): Issue
    {
        // Spec 7.5: a due date that moves (or shift_successors: true) may shift successors. Their projects, then their rows
        // and this one, are locked first, in id order, as every other writer takes them; read before the transaction so the
        // snapshot it opens comes after those locks. Only the issues that would move are locked. The whole thing runs under
        // the workspace's link lock (taken first, holding no row), so no precedes link is added meanwhile; the set is read
        // again once the rows are held, and a change in it (a date edited meanwhile) is a 409.
        return ($may = $this->mayShift($data, $actor, $action)) ? $this->links->withLinkLock($issue, fn () => $this->save($issue, $actor, $data, $action, $may)) : $this->save($issue, $actor, $data, $action, $may);
    }

    private function save(Issue $issue, User $actor, array $data, string $action, bool $may): Issue
    {
        $due = fn (Issue $current) => array_key_exists('due_date', $data) ? $data['due_date'] : $current->due_date?->format('Y-m-d');
        $reach = $may ? $this->links->shiftable($issue, $actor, $due($issue)) : [];
        // 9-R8: the rows this save checks the level against, found before the transaction so they are locked with this issue in id order.
        $related = $this->hierarchyLockIds($issue, $actor, $data);

        return DB::transaction(function () use ($issue, $actor, $data, $action, $reach, $may, $due, $related) {
            // The project row first (as moves and column changes do), so the status read can't race a column delete.
            $reparent = array_key_exists('parent', $data) || array_key_exists('epic', $data);
            $projects = [...(isset($data['status']) || isset($data['resolution']) || array_key_exists('fix_versions', $data) || array_key_exists('affects_versions', $data) || $reparent ? [$issue->project_id] : []), ...array_values($reach)];
            // Every save holds its own project row too (FOR SHARE unless it is one of the above, chosen here so a transaction
            // never upgrades a lock), all in id order, and checks it under the lock: an archive committed since the policy
            // check is seen, and one that starts now waits for this save (5-R2).
            foreach (collect([...$projects, $issue->project_id])->unique()->sort() as $id) {
                $row = Project::whereKey($id)->when(in_array($id, $projects, true), fn ($q) => $q->lockForUpdate(), fn ($q) => $q->sharedLock())->firstOrFail();
                $id === $issue->project_id && ProjectPolicy::ensureWritable($row);
            }
            // After the project rows and before any issue, type or field row (CLAUDE.md: project → workspace → issue), so a suspension
            // or archive (workspace row) can't commit between the checks and this write, a run start (workspace row, then the issue)
            // and a settings write (workspace row, then type and field rows) can't close a cycle, and an agent's Done request
            // (its insert share-locks the workspace row) never asks for it after an issue row.
            EnsureWorkspaceWritable::lockShared(Project::whereKey($issue->project_id)->value('workspace_id'));
            if ($reach || $related) {
                Issue::withTrashed()->whereIn('id', [$issue->id, ...array_keys($reach), ...$related])->orderBy('id')->lockForUpdate()->get(['id']);
            }
            // Then the issue row, and the issue as it is now: a copy loaded earlier may be stale, and the version check
            // and the bump below can't interleave with another save (Review Focus 3).
            // A locking read: it sees the latest committed row even if this transaction read the issue before (REPEATABLE READ).
            $issue->setRawAttributes(Issue::withTrashed()->whereKey($issue->id)->lockForUpdate()->firstOrFail()->getAttributes(), true)->unsetRelations();
            if ($issue->trashed()) {
                // Deleted after the caller loaded it: the same 404 as asking for a deleted issue (its project was unset above).
                $issue->load('project');
                throw self::issueNotFound($issue);
            }
            if (isset($data['version']) && (int) $data['version'] !== $issue->version) {
                throw EditConflict::issue($issue, (int) $data['version'], $actor);
            }
            if ($may && array_diff_key($this->links->shiftable($issue, $actor, $due($issue)), $reach)) {
                // Another issue would move now that the rows are held (a date was edited meanwhile): one isn't locked, so nothing is saved.
                throw ValidationException::withMessages(['due_date' => 'Links or dates changed while shifting. Try again.'])->status(409);
            }
            $issue->loadMissing(self::DISPLAY);
            $before = $this->snapshot($issue);
            [$fromStatus, $fromSprint, $fromParent] = [$issue->status, $issue->sprint, $issue->parent_id];
            $wasDone = $issue->status->isDone();
            [$attributes, $labelIds, $status, $versionIds, $values, $given] = $this->resolveInput($issue->project, $actor, $data, $issue, restoring: $action === 'undid');
            // Read before the write below: what the values were (only when some are written or dropped).
            $before += $values ? $this->fieldValues->readable($issue) : [];
            $retype = $given && $given->id !== $issue->issue_type_id ? $given : null;
            [$resolution, $original] = $this->resolution($issue->project, $issue, $status, $data, $actor);
            $this->checkDates($attributes, $issue);
            // 10-R10: a person's or agent's own move into a column at its WIP limit warns; Undo, overwrite and approvals don't.
            $wip = $action === 'updated' && $status ? $this->wipLimit($issue, $status) : null;
            $wip = $wip && $wip['count'] >= $wip['limit'] ? $wip : null;
            $web = ActivityLogger::via($actor) === 'web';
            if ($action === 'updated' && ($status || $retype) && empty($data['confirm'])) {
                // 2-D4 under `confirm`, a WIP limit (web only: API and MCP callers just get a warning) under `wip_limit`, a
                // retype dropping values (11-R12) under `custom_fields_dropped`; one confirm: true answers them all. The web
                // confirm dialog shows the sentences; API and MCP callers are told how to go ahead.
                $refusal = array_filter([
                    'confirm' => $status && ($links = $this->links->warnings($issue, $status, $actor)) ? implode(' ', $links).($web ? '' : ' Send confirm: true to move it anyway.') : null,
                    'wip_limit' => $wip && $web ? self::wipQuestion($wip, $issue->key) : null,
                    'custom_fields_dropped' => $retype && ($dropped = $this->fieldValues->retypeQuestion($issue, $retype)) ? $dropped.($web ? '' : ' Send confirm: true to change it anyway.') : null,
                ]);
                if ($refusal) {
                    throw ValidationException::withMessages($refusal);
                }
            }

            $issue->heldApproval = null;
            $held = $status && $this->approvals->needsApproval($issue, $status, $agent = $actor->agent());
            if ($held) {
                // The issue doesn't move, so it doesn't count toward the limit.
                $wip = null;
                unset($attributes['status_id']);
                // The issue stays where it is, so its resolution does too; the request carries the new one.
                $resolution = [];
            }

            $issue->update([...$attributes, ...$resolution]);
            if ($labelIds !== null) {
                $issue->labels()->sync($labelIds);
            }
            $this->syncVersions($issue, $versionIds, $actor);
            $this->fieldValues->write($issue, $values);
            if ($issue->parent_id !== $fromParent) {
                $this->history->scopeChanged($issue, 'parent', array_filter([$issue->parent_id]), array_filter([$fromParent]), $actor);
            }
            $issue->load(array_slice(self::DISPLAY, 1));

            $after = $this->snapshot($issue) + ($values ? $this->fieldValues->readable($issue) : []);
            // 11-R13: a value set or cleared is a key on one side only.
            [$before, $after] = [$before + array_fill_keys(array_keys($after), null), $after + array_fill_keys(array_keys($before), null)];
            $changes = collect($before)
                ->filter(fn ($value, $field) => $value !== $after[$field])
                // The full values decide what changed (1-D4); a long description (or long text field) is shortened only for the log.
                ->map(fn ($value, $field) => $field === 'description' || str_starts_with($field, 'field:')
                    ? ['from' => $value === null ? null : Str::limit($value, 200), 'to' => $after[$field] === null ? null : Str::limit($after[$field], 200)]
                    : ['from' => $value, 'to' => $after[$field]])
                ->all();

            if ($changes && isset($data['shifted_by'])) {
                // Only IssueService sets it, for a successor moved by LinkService::shift: the key of the issue that moved.
                $changes['shifted_by'] = ['from' => null, 'to' => $data['shifted_by']];
            }
            if ($original && $resolution) {
                $changes['duplicate_of'] = ['from' => null, 'to' => $original->key];
                $this->linkDuplicate($issue, $original, $actor);
            }
            if ($changes) {
                $issue->increment('version');
            }
            if (isset($changes['assignee']) && $issue->assignee) {
                $this->watchers->autoWatch($issue, $issue->assignee);
            }
            if ($held) {
                // After the bump, so the request remembers the version this change left the issue at.
                $issue->heldApproval = $this->approvals->requestDone($issue, $actor, $agent, $status, $data['reason'] ?? null, isset($data['resolution']) ? Resolution::from($data['resolution']) : null, $data['duplicate_of'] ?? null);
            }
            if (isset($changes['status']) || isset($changes['resolution'])) {
                $this->history->statusChanged($issue, $fromStatus, $issue->status, $actor, $issue->resolution);
            }
            if (isset($changes['sprint'])) {
                $this->history->sprintChanged($issue, $fromSprint, $issue->sprint, $actor, ['points' => $before['story_points'], 'hours' => $before['estimate_hours']]);
            }
            foreach (['story_points' => 'points', 'estimate_hours' => 'hours'] as $field => $unit) {
                if (isset($changes[$field])) {
                    $this->history->estimateChanged($issue, $changes[$field]['from'], $changes[$field]['to'], $actor, $unit);
                }
            }
            if ($changes) {
                // Leaving Done is a reopen (spec 7.4); an undo, an overwrite or an approval keeps its own action.
                $reopened = $wasDone && ! $issue->status->isDone();
                if ($reopened && $action !== 'updated') {
                    // An Undo keeps its own entry (and its changes) but still leaves the reopen marker before it.
                    $this->activity->log($issue, $actor, 'reopened');
                }
                $this->activity->log($issue, $actor, $reopened && $action === 'updated' ? 'reopened' : $action, $changes);
            }
            $this->shiftSuccessors($issue, $actor, $data, $action, isset($changes['due_date']));
            // The full texts, not the shortened ones in the log.
            // Only a person's or agent's own write of the text mentions: not an approval. An Undo takes back the rows the edit added but never notifies.
            $issue->warnings = isset($changes['description']) && in_array($action, ['updated', 'overwrote', 'undid'], true) ? $this->mentions->sync($issue, null, $before['description'], $after['description'] ?? '', $actor, notify: $action !== 'undid') : [];
            if ($wip && isset($changes['status'])) {
                $issue->warnings[] = ['code' => 'wip_limit', 'message' => "{$wip['column']} is over its WIP limit (".($wip['count'] + 1)." of {$wip['limit']}) with {$issue->key}."];
            }

            return $issue;
        });
    }

    /**
     * 10-R10: when moving $issue into $to enters another column that has a WIP limit, that column's name, its limit and
     * how many board issues (level 0/−1, live, not cleared by 10-R9) are in it besides $issue; else null. Inside a move it
     * is read under the project row lock the save takes (10-R18), so two moves into a full column run in turn.
     *
     * shortcut: creating an issue straight into a full column doesn't warn (10-R10 checks moves only), add it if owners ask.
     *
     * @return ?array{column: string, column_id: int, count: int, limit: int}
     */
    public function wipLimit(Issue $issue, Status $to): ?array
    {
        // Cheap exits first: most moves are in projects without limits (one exists() query, BulkEditService caches it per project).
        if ($issue->issueType->level >= 1 || $to->id === $issue->status_id || ! $this->hasWipLimits($issue->project)) {
            return null;
        }
        $columns = $issue->project->columns()->with(['statuses', 'wipLimit'])->get();
        $target = $columns->first(fn (Column $c) => $c->statuses->contains($to->id));
        if (! $target?->wipLimit || $target->statuses->contains($issue->status_id)) {
            return null;
        }
        $count = Issue::where('project_id', $issue->project_id)->onBoard()->whereIn('status_id', $target->statuses->modelKeys())
            ->whereKeyNot($issue->id)->tap(fn ($q) => BoardService::notCleared($q, BoardService::cutoff($issue->project)))->count();

        return ['column' => $target->name, 'column_id' => $target->id, 'count' => $count, 'limit' => $target->wipLimit->limit];
    }

    /** 10-R10: whether any column of $project has a WIP limit (one query). */
    public function hasWipLimits(Project $project): bool
    {
        return ColumnWipLimit::whereIn('column_id', $project->columns()->select('id'))->exists();
    }

    /** 10-R10: the web confirm's sentence for $key going into a column already holding $wip['count'] issues. */
    public static function wipQuestion(array $wip, string $key): string
    {
        return "{$wip['column']} is ".($wip['count'] > $wip['limit'] ? 'over' : 'at')." its limit ({$wip['count']} of {$wip['limit']}). Move {$key} anyway?";
    }

    /**
     * Spec 7.5, 2-R6: could this update shift successors? Only a person's or agent's own change does (not an Undo or an
     * approval), and not when shift_successors is false or the owner's saved choice is never.
     */
    private function mayShift(array $data, User $actor, string $action): bool
    {
        $explicit = $this->shiftChoice($data);

        return in_array($action, ['updated', 'overwrote'], true) && ($explicit ?? (array_key_exists('due_date', $data) && $this->dateShift($actor, $data) === DateShift::Always)) === true;
    }

    /** shift_successors as given (true, false), or null when absent. */
    private function shiftChoice(array $data): ?bool
    {
        return isset($data['shift_successors']) ? filter_var($data['shift_successors'], FILTER_VALIDATE_BOOL) : null;
    }

    /** The saved choice of the person ($actor is the owner for an agent). */
    private function dateShift(User $actor, array $data = []): DateShift
    {
        // shift_mode is set only by updateMany (bulk proposes and never shifts), never by a caller.
        return DateShift::tryFrom((string) ($data['shift_mode'] ?? $actor->date_shift)) ?? DateShift::Ask;
    }

    /**
     * After the issue itself is saved: shift its successors (always, or shift_successors: true), or with "ask" leave them
     * and put the proposal on the issue for the response (2-R6). $dueMoved: this update changed the due date.
     */
    private function shiftSuccessors(Issue $issue, User $actor, array $data, string $action, bool $dueMoved): void
    {
        $explicit = $this->shiftChoice($data);
        $choice = $explicit === null ? ($dueMoved ? $this->dateShift($actor, $data) : DateShift::Never) : ($explicit ? DateShift::Always : DateShift::Never);
        if (! $issue->due_date || ! in_array($action, ['updated', 'overwrote'], true) || $choice === DateShift::Never) {
            return;
        }
        if ($choice === DateShift::Always) {
            $this->links->shift($issue, $actor);
        } else {
            try {
                $shifts = $this->links->proposedShifts($issue, $actor) ?: null;
            } catch (ValidationException) {
                // Too many to walk: "ask" never refuses. The date is saved and the empty list tells the resource to say why.
                $shifts = [];
            }
            $issue->proposedShifts = $shifts;
        }
    }

    /** Spec 7.5: the start can't be after the due date; $attributes are what this save sets, $issue (if any) what it has now. */
    private function checkDates(array $attributes, ?Issue $issue): void
    {
        $date = fn (string $field) => array_key_exists($field, $attributes) ? $attributes[$field] : $issue?->{$field}?->format('Y-m-d');
        if (($start = $date('start_date')) && ($due = $date('due_date')) && $start > $due) {
            throw ValidationException::withMessages(['start_date' => "The start date ({$start}) can't be after the due date ({$due})."]);
        }
    }

    /**
     * Create several issues in one transaction: all or nothing. Item errors are keyed "issues.{i}.{field}".
     *
     * @return Collection<int, Issue>
     */
    public function createMany(Project $project, User $actor, array $items): Collection
    {
        return DB::transaction(fn () => collect($items)->values()->map(
            fn ($data, $i) => $this->forItem("issues.{$i}", fn () => $this->create($project, $actor, $data))
        ));
    }

    /** Runs $fn (many creates or checks) with field definitions read once: FieldValueService::batch. */
    public function batch(\Closure $fn): mixed
    {
        return $this->fieldValues->batch($fn);
    }

    /** create()'s input checks for $data, writing nothing: what the CSV import preview runs on each row (5-R17). */
    public function check(Project $project, User $actor, array $data): void
    {
        [$attributes] = $this->resolveInput($project, $actor, $data, null);
        $this->checkDates($attributes, null);
    }

    /**
     * Update several issues, each addressed by "key", in one transaction: all or nothing.
     * Each issue is authorized separately. Item errors are keyed "updates.{i}.{field}".
     *
     * @return Collection<int, Issue>
     */
    public function updateMany(User $actor, array $items): Collection
    {
        $items = collect($items)->values();
        // Found and authorized before the transaction, so its first plain read comes after the locks below and sees
        // what other saves committed while it waited (REPEATABLE READ): the 409 then shows the real version and changes.
        $issues = $items->map(function ($data, $i) use ($actor) {
            $issue = $this->forItem("updates.{$i}", fn () => $this->resolve($actor, $data['key']), as: 'key');
            Gate::forUser($actor)->authorize('update', $issue);
            // Shifting takes locks in an order a bulk call can't keep, so it is one issue at a time (spec 7.5).
            if (filter_var($data['shift_successors'] ?? false, FILTER_VALIDATE_BOOL)) {
                $this->forItem("updates.{$i}", fn () => throw ValidationException::withMessages(['shift_successors' => "Bulk updates don't shift successors. Update {$data['key']} on its own with shift_successors: true."]));
            }

            return $issue;
        });

        // 9-R8: the parents named, and a retyped issue's parent and children, join the up-front lock below.
        $parents = $issues->flatMap(fn ($issue, $i) => $this->hierarchyLockIds($issue, $actor, $items[$i]));

        return DB::transaction(function () use ($actor, $items, $issues, $parents) {
            // Every project row first, in id order, before any issue row: the order move and approve use, so no deadlock.
            $projects = Project::whereIn('id', $issues->pluck('project_id')->unique())->orderBy('id')->lockForUpdate()->get(['id', 'workspace_id']);
            // As save() does for one issue, before any issue row (each update() then re-takes it, already held).
            $projects->pluck('workspace_id')->unique()->sort()->each(fn ($id) => EnsureWorkspaceWritable::lockShared($id));
            // Then every issue row and every parent named, in id order, so all stale items are found before anything changes (1-R11, 9-R8).
            $versions = Issue::whereIn('id', $issues->pluck('id')->merge($parents)->unique()->sort()->values())->orderBy('id')->lockForUpdate()->pluck('version', 'id');
            // Deleted meanwhile: the same not-found error as if it had been gone before the call.
            $issues->reject(fn ($issue) => $versions->has($issue->id))->each(fn ($issue, $i) => $this->forItem("updates.{$i}", fn () => $this->resolve($actor, $items[$i]['key']), as: 'key'));
            $stale = $issues->filter(fn ($issue, $i) => isset($items[$i]['version']) && (int) $items[$i]['version'] !== $versions[$issue->id]);
            if ($stale->isNotEmpty()) {
                throw EditConflict::bulk($stale->map(fn ($issue, $i) => EditConflict::issue($issue->refresh(), (int) $items[$i]['version'], $actor))->values()->all());
            }

            // Checked once above, against the versions the call was sent with: two items for one issue both carry the
            // version read before the call. update() reads each issue afresh, as an earlier item may have changed it.
            // 2-D4: every warned item is named, then nothing is saved (the throw rolls the whole call back).
            $warned = [];
            $updated = $issues->map(function ($issue, $i) use ($actor, $items, &$warned) {
                try {
                    return $this->forItem("updates.{$i}", fn () => $this->update($issue, $actor, [...collect($items[$i])->except(['key', 'version'])->all(), 'shift_mode' => 'ask']));
                } catch (ValidationException $e) {
                    // Only the asks (2-D4, a WIP limit for a web session caller, a retype dropping values) are gathered; anything else stops here.
                    if (array_diff(array_keys($e->errors()), ["updates.{$i}.confirm", "updates.{$i}.wip_limit", "updates.{$i}.custom_fields_dropped"])) {
                        throw $e;
                    }
                    $warned += $e->errors();
                }
            });
            if ($warned) {
                throw ValidationException::withMessages($warned);
            }

            return $updated;
        });
    }

    /** Run one bulk item, re-keying its validation errors under $prefix (or $prefix.$as) and prefixing messages. */
    private function forItem(string $prefix, callable $run, ?string $as = null): mixed
    {
        try {
            return $run();
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $field) => [
                "{$prefix}.".($as ?? $field) => array_map(fn ($m) => "[{$prefix}] {$m}", $messages),
            ])->all());
        }
    }

    /**
     * Soft delete: the issue and its level −1 children disappear everywhere but keep their rows, keys and history
     * until issues:purge removes them. Other children keep their parent_id; the deleted parent just isn't shown (9-R9).
     */
    public function delete(Issue $issue, User $actor): Activity
    {
        $ids = $this->withSubtaskIds($issue);

        return DB::transaction(function () use ($issue, $actor, $ids) {
            ProjectPolicy::lockWritable($issue->project_id);
            // Then the issue rows, held and read again: of two deletes, the second finds it deleted and gets the 404 a later
            // request would, with no second stamp, activity or event (PR 112 review).
            $this->lockRows($ids)->get($issue->id)?->trashed() === false || throw self::issueNotFound($issue);
            // One timestamp for the issue and its sub-tasks, so restore() can tell them from sub-tasks deleted earlier.
            // shortcut: second precision, so a sub-task deleted in the same second as its parent is restored with it.
            $at = now()->startOfSecond();
            // Listed again: the project row now keeps a sub-task from being added.
            Issue::whereKey($this->withSubtaskIds($issue))->update(['deleted_at' => $at]);
            $issue->setAttribute('deleted_at', $at)->syncOriginal();

            return $this->activity->log($issue, $actor, 'deleted');
        });
    }

    /** Bring a deleted issue back, with the sub-tasks that were deleted along with it. */
    public function restore(Issue $issue, User $actor): Issue
    {
        $issue->loadMissing('project');
        // Only a level −1 issue needs its parent back first; others come back on their own (9-R9).
        $parentId = $issue->issueType->level < 0 ? $issue->parent_id : null;
        $ids = array_filter([...$this->withSubtaskIds($issue), $parentId]);

        return DB::transaction(function () use ($issue, $actor, $ids, $parentId) {
            ProjectPolicy::lockWritable($issue->project_id);
            // As delete(): a restore that finds it restored already is the 404 a later request would get. Its sub-tasks go by
            // the deletion time read under the lock, not the caller's copy.
            $rows = $this->lockRows($ids);
            $row = $rows->get($issue->id);
            $row?->trashed() || throw self::issueNotFound($issue);
            // The parent is locked too, so it can't be deleted between this check and the restore (PR 113 review).
            $parent = $parentId ? $rows->get($parentId) : null;
            if ($parent?->trashed()) {
                throw ValidationException::withMessages([
                    'issue' => "{$issue->key} is a sub-task of {$issue->project->key}-{$parent->number}, which is deleted. Restore {$issue->project->key}-{$parent->number} first.",
                ]);
            }
            Issue::onlyTrashed()->whereKey($this->withSubtaskIds($issue))->where('deleted_at', $row->deleted_at)->restore();
            $issue->setAttribute('deleted_at', null)->syncOriginal();
            $this->activity->log($issue, $actor, 'restored');

            return $issue;
        });
    }

    /**
     * $issue's id and its level −1 children's, deleted ones too: the rows a delete or restore writes. Read before the
     * transaction, for lockRows(), so the snapshot it opens comes after the locks (as hierarchyLockIds()).
     *
     * @return list<int>
     */
    public function withSubtaskIds(Issue $issue): array
    {
        return Issue::withTrashed()->where(fn ($q) => $q->whereKey($issue->id)->orWhere(fn ($q) => $q->where('parent_id', $issue->id)->subtaskLevel()))->pluck('id')->all();
    }

    /** Locks the issue rows FOR UPDATE in id order, the one order for several issues (a retype holds a sub-task, then its parent). @return EloquentCollection<int, Issue> by id, deleted ones too */
    public function lockRows(array $ids): EloquentCollection
    {
        return Issue::withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    private static function issueNotFound(Issue $issue): ValidationException
    {
        return ValidationException::withMessages(['issue' => "Issue {$issue->key} was not found. Search the project's issues to find the right key."])->status(404);
    }

    /**
     * Deleted issues of a project, newest first, for the Admin list in project settings.
     *
     * @return list<array{key: string, title: string, deleted_at: string, deleted_by: ?string}>
     */
    public function deleted(Project $project): array
    {
        return $project->issues()->onlyTrashed()
            // Level −1 issues deleted with their parent come back with it, so only the parent is listed.
            ->where(fn ($q) => $q->whereNull('parent_id')->orWhereHas('parent')->orWhereNot(fn ($q) => $q->subtaskLevel()))
            ->with(['activities' => fn ($q) => $q->where('action', 'deleted')->with('user')->latest('id')])
            ->latest('deleted_at')
            ->limit(200)
            ->get()
            ->map(fn (Issue $issue) => [
                'key' => "{$project->key}-{$issue->number}",
                'title' => $issue->title,
                'deleted_at' => $issue->deleted_at->toIso8601String(),
                'deleted_by' => $issue->activities->first()?->user?->name,
            ])
            ->all();
    }

    /** Find a deleted issue by key, with the same errors as resolve(). */
    public function resolveDeleted(User $user, string $key): Issue
    {
        return $this->resolve($user, $key, deleted: true);
    }

    /** Find an issue by key ("WEB-12", case-insensitive) in a project the user belongs to. */
    public function resolve(User $user, string $key, bool $deleted = false): Issue
    {
        if (! preg_match('/^([A-Za-z][A-Za-z0-9]{1,9})-(\d+)$/', trim($key), $m)) {
            throw ValidationException::withMessages([
                'issue' => "\"{$key}\" is not an issue key. Issue keys look like WEB-12.",
            ])->status(404);
        }

        $project = $this->projects->resolve($user, $m[1]);
        $issue = $project->issues()->when($deleted, fn ($q) => $q->onlyTrashed())->where('number', $m[2])->first();

        if (! $issue) {
            throw ValidationException::withMessages([
                'issue' => "Issue {$project->key}-{$m[2]} was not found. Search the project's issues to find the right key.",
            ])->status(404);
        }

        return $issue->setRelation('project', $project);
    }

    /** The issue for the peek drawer (?issue=KEY): null for anything the user can't open, never an error. */
    public function peek(User $user, mixed $key): ?Issue
    {
        try {
            return is_string($key) && $key !== '' ? $this->resolve($user, $key) : null;
        } catch (ValidationException) {
            return null;
        }
    }

    /** Load what IssueResource needs for the full single-issue view, with the links $viewer can see (2-D2). */
    public function loadFull(Issue $issue, User $viewer): Issue
    {
        $issue->links = $this->links->visibleLinks($issue, $viewer);
        $issue->setAttribute('blocked', collect($issue->links['is blocked by'] ?? [])->contains(fn ($l) => $l['category'] !== StatusCategory::Done->value));

        foreach ($this->watchers->summary($issue, $viewer) as $field => $value) {
            $issue->setAttribute($field, $value);
        }

        $issue->loadMissing(self::DISPLAY);
        $issue->scheduleWarning = $this->links->scheduleWarning($issue, $viewer);
        $issue->devLinks = DevLink::forIssue($issue);

        // 9-R11, 9-R12: only what the viewer can see; an Initiative's children may live in other projects (Review Focus 1).
        $issue->setRelation('children', $this->tree->children($issue, $viewer));
        $issue->rollup = $this->tree->rollup($issue, $viewer);
        $issue->ancestors = array_map(IssueTreeService::crumb(...), $this->tree->ancestors($issue, $viewer));

        return $issue->load([
            'comments' => fn ($q) => $q->with(['author', 'agent.owner', 'reactions.user', 'reactions.agent.owner'])->oldest()->limit(100),
            // shortcut: unbounded (a cap would hide files from agents, who have no attachment list to page); cap with paging if issues collect hundreds.
            'attachments' => fn ($q) => $q->with(['user', 'agent.owner'])->orderBy('id'),
            'pendingApprovals.agent.owner',
        ]);
    }

    /** Sort keys accepted by sort(); prefix with "-" for descending. */
    public const SORTS = ['key', 'title', 'type', 'priority', 'status', 'assignee', 'story_points', 'estimate', 'due_date', 'created', 'updated'];

    /** Apply the filter model (FilterService; old flat params too, 4-R3) to $query for $viewer. */
    public function filter(Builder $query, array $filters, User $viewer): Builder
    {
        return $this->filters->apply($query, $this->filters->normalize($filters, $viewer), $viewer);
    }

    /**
     * Filtered and sorted issues in one project, or across all of the user's projects (no paging, no eager loads).
     * $params: filters (see filter()), sort. Text search with no chosen sort ranks by relevance, then newest (4-R6).
     */
    public function query(User $user, ?Project $project, array $params): Builder
    {
        $filter = $this->filters->normalize($params, $user);
        // 5-R3: archived projects are left out of cross-project results unless the filter names one.
        $query = $project
            ? $project->issues()->getQuery()
            : Issue::whereIn('project_id', $user->accessibleProjects()->when(empty($filter['project']), fn ($q) => $q->active())->select('projects.id'));

        $this->filters->apply($query, $filter, $user);
        if (empty($params['sort']) && isset($filter['q'])) {
            $this->filters->orderByRelevance($query, $filter['q']);
        }

        return $this->sort($query, $params['sort'] ?? null);
    }

    /**
     * Filtered, sorted, paginated issues in one project, or across all of the user's projects.
     * $params: filters (see filter()), sort, per_page (max 100), page or cursor.
     */
    public function list(User $user, ?Project $project, array $params): LengthAwarePaginator
    {
        [$perPage, $page] = Pagination::resolve($params['cursor'] ?? null, $params['per_page'] ?? null, $params['page'] ?? null, max: $params['max_per_page'] ?? 100);

        return $this->query($user, $project, $params)
            ->withBlocked($user)
            ->withPr()
            ->with(self::DISPLAY)
            ->paginate($perPage, page: $page);
    }

    /** Order by one of SORTS ("-" prefix = descending); ties break by id in the same direction. */
    public function sort(Builder $query, ?string $sort): Builder
    {
        $sort = $sort ?: '-key';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $field = ltrim($sort, '-');
        if (str_starts_with($field, 'field.')) {
            return $this->sortByField($query, substr($field, 6), $direction)->orderBy('issues.id', $direction);
        }

        match ($field) {
            'key' => $query->orderBy('issues.project_id', $direction)->orderBy('issues.number', $direction),
            'priority' => $query->orderByRaw('FIELD(issues.priority, '.$this->quoted(IssuePriority::values()).') '.$direction),
            // 9-R13: higher levels first, then by name.
            'type' => $query->orderBy(IssueType::select('level')->whereColumn('issue_types.id', 'issues.issue_type_id'), $direction === 'asc' ? 'desc' : 'asc')
                ->orderBy(IssueType::select('name')->whereColumn('issue_types.id', 'issues.issue_type_id'), $direction),
            // Board order: the mapped column's position, then the status's place in that column.
            'status' => $query->orderBy($this->mappedColumn('columns.position'), $direction)->orderBy($this->mappedColumn('column_statuses.position'), $direction),
            'assignee' => $query->orderBy(User::select('name')->whereColumn('users.id', 'issues.assignee_id'), $direction),
            // 10-R2: each issue's estimate in its own project unit.
            'estimate' => $query->orderByRaw(Issue::ESTIMATE_SQL.' '.$direction),
            'created' => $query->orderBy('issues.created_at', $direction),
            'updated' => $query->orderBy('issues.updated_at', $direction),
            default => $query->orderBy("issues.{$field}", $direction),
        };

        return $query->orderBy('issues.id', $direction);
    }

    /**
     * 11-R14: by a field's value where the field is on the issue's type, empty last in both directions. A select sorts by
     * option order (11-R8), a person by name, a checkbox ticked first.
     */
    private function sortByField(Builder $query, string $key, string $direction): Builder
    {
        $field = $this->filters->sortField($key);
        $value = DB::table('issue_field_values as v')->join('issue_type_fields as b', 'b.custom_field_id', '=', 'v.custom_field_id')
            ->whereColumn('v.issue_id', 'issues.id')->whereColumn('b.issue_type_id', 'issues.issue_type_id')->where('v.custom_field_id', $field->id)->where('v.seq', 0);
        $ids = array_map('intval', array_column($field->options ?? [], 'id'));
        match ($field->type) {
            FieldType::Select => $value->selectRaw($ids ? 'FIELD(v.value_number, '.implode(', ', $ids).')' : 'v.value_number'),
            FieldType::User => $value->join('users as u', 'u.id', '=', 'v.value_user_id')->select('u.name'),
            FieldType::Date => $value->select('v.value_date'),
            default => $value->select('v.value_number'),
        };

        return $query->orderByRaw('('.$value->toSql().') is null', $value->getBindings())->orderBy($value, $direction);
    }

    /** $field of the issue's status mapping in its own project, as an order-by subquery. */
    private function mappedColumn(string $field): Builder
    {
        return Column::select($field)->join('column_statuses', 'column_statuses.column_id', '=', 'columns.id')
            ->whereColumn('column_statuses.status_id', 'issues.status_id')->whereColumn('columns.project_id', 'issues.project_id');
    }

    private function quoted(array $values): string
    {
        return collect($values)->map(fn ($v) => "'{$v}'")->implode(', ');
    }

    private function nextNumber(Project $project): int
    {
        // Row lock serialises concurrent creates in the same project; unique(project_id, number) is the backstop.
        $locked = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
        $locked->increment('issue_counter');

        return $locked->issue_counter;
    }

    /**
     * Turn the shared input shape into column values. Only keys present in $data are touched.
     *
     * @return array{0: array<string, mixed>, 1: ?list<int>, 2: ?Status, 3: array<string, list<int>>, 4: array<int, list<array<string, mixed>>>} the status when `status` was given; the version ids by relation (fixVersions, affectsVersions) for the keys given; the custom field rows to write (FieldValueService::resolve)
     */
    private function resolveInput(Project $project, User $actor, array $data, ?Issue $issue, bool $restoring = false, ?string $cloneOf = null): array
    {
        $attributes = [...collect($data)->only(['title', 'description', 'story_points', 'estimate_hours', 'due_date', 'start_date'])->all(), ...$this->estimateInput($project, $data)];
        $labelIds = $status = null;
        $versionIds = [];

        $workspace = $project->loadMissing('workspace')->workspace;
        $type = isset($data['type']) ? $this->types->resolve($workspace, $data['type']) : null;
        if (isset($data['priority'])) {
            $attributes['priority'] = IssuePriority::from($data['priority']);
        }
        if (isset($data['status'])) {
            $status = $this->statuses->resolveFor($project, $data['status']);
            $attributes['status_id'] = $status->id;
        }
        if (array_key_exists('assignee', $data)) {
            $attributes['assignee_id'] = $data['assignee'] === null ? null : $this->resolveAssigneeId($project, $data['assignee'], $issue, $restoring);
        }
        if (array_key_exists('group', $data)) {
            $attributes['group_id'] = $data['group'] === null ? null : $this->resolveTeamId($project, $data['group'], $issue?->group);
        }
        if (array_key_exists('sprint', $data)) {
            if ($data['sprint'] === null) {
                $attributes['sprint_id'] = null;
            } elseif (Project::whereKey($project->id)->sharedLock()->value('sprints_enabled')) {
                // A locking read, so a save that waited for the settings change sees it.
                $attributes['sprint_id'] = $this->resolveOpenSprintId($project, (string) $data['sprint']);
            } elseif ($refusal = SprintService::offRefusal($project, $issue?->sprint, (string) $data['sprint'])) {
                throw ValidationException::withMessages(['sprint' => $refusal]);
            }
        }
        if (array_key_exists('labels', $data)) {
            $labelIds = $this->resolveLabelIds($project, $data['labels'] ?? []);
        }
        foreach (['fix_versions' => 'fixVersions', 'affects_versions' => 'affectsVersions'] as $key => $relation) {
            if (array_key_exists($key, $data)) {
                $versionIds[$relation] = $this->versions->resolveIds($project, $data[$key] ?? [], $issue, $restoring, $key);
            }
        }

        [$sent, $parent, $field] = $this->parentInput($actor, $data, $issue);
        if ($sent) {
            $attributes['parent_id'] = $parent?->id;
        }

        // 9-R3: a new issue without a type gets the default for where it sits.
        $type ??= $issue ? null : $this->types->defaultFor($workspace, $parent?->issueType->level);
        if ($type) {
            $attributes['issue_type_id'] = $type->id;
        }
        if (! $issue || $sent || isset($data['type'])) {
            $this->validateParent($actor, $issue, $type ?? $issue->issueType, $parent, $project, $sent, $field);
        }
        // 11-R10 to 11-R12: on create (defaults, required), when sent, and on a retype (values its type lacks).
        $values = ! $issue || array_key_exists('custom_fields', $data) || ($type && $type->id !== $issue->issue_type_id)
            ? $this->fieldValues->resolve($project, $type ?? $issue->issueType, (array) ($data['custom_fields'] ?? []), $issue, $restoring, $cloneOf)
            : [];

        return [$attributes, $labelIds, $status, $versionIds, $values, $issue ? $type : null];
    }

    /**
     * 10-R2: `estimate` is written in the project's unit: points take whole numbers, hours halves. Sent with that unit's own
     * key it is refused; the other unit's key is written as well. Checked here, so every input path (REST, MCP, web, bulk,
     * CSV import, change sets) gets the same rule and message.
     *
     * @return array<string, int|float|null> the column and its value, or nothing when `estimate` wasn't sent
     */
    private function estimateInput(Project $project, array $data): array
    {
        if (! array_key_exists('estimate', $data)) {
            return [];
        }
        $column = $project->estimateColumn();
        if (array_key_exists($column, $data)) {
            throw ValidationException::withMessages(['estimate' => 'Send estimate only.']);
        }
        $value = $data['estimate'];
        if ($value === null || $value === '') {
            return [$column => null];
        }
        if (! is_numeric($value) || $value < 0) {
            throw ValidationException::withMessages(['estimate' => 'The estimate must be a number, 0 or more.']);
        }
        $value = (float) $value;
        if ($column === 'story_points') {
            return match (true) {
                floor($value) !== $value => throw ValidationException::withMessages(['estimate' => "{$project->key} estimates in story points: send a whole number, e.g. 3."]),
                $value > 1000 => throw ValidationException::withMessages(['estimate' => 'Story points go up to 1000.']),
                default => [$column => (int) $value],
            };
        }

        return match (true) {
            floor($value * 2) !== $value * 2 => throw ValidationException::withMessages(['estimate' => 'Hours take halves: 2 or 2.5.']),
            $value > 999.5 => throw ValidationException::withMessages(['estimate' => 'Hours go up to 999.5.']),
            default => [$column => $value],
        };
    }

    /**
     * 10-R19: a fix-version change (not affects) is a scope change, recorded from sync's own diff.
     *
     * @param  array<string, list<int>>  $ids  by relation, only for the lists the input carried
     */
    private function syncVersions(Issue $issue, array $ids, User $actor): void
    {
        foreach ($ids as $relation => $list) {
            $diff = $issue->{$relation}()->sync($list);
            if ($relation === 'fixVersions') {
                $this->history->scopeChanged($issue, 'version', $diff['attached'], $diff['detached'], $actor);
            }
        }
    }

    /**
     * Spec 7.4, the one place the resolution rule lives (web, REST, MCP, bulk and approvals all come through update):
     * entering a Done-category status sets a resolution (default Done) and resolved_at, leaving clears both, and a
     * resolution only goes with a Done status. $to is the status asked for, or null to stay where the issue is.
     *
     * @return array{0: array<string, mixed>, 1: ?Issue} the columns to save, and the original for a Duplicate
     */
    private function resolution(Project $project, ?Issue $issue, ?Status $to, array $data, User $actor): array
    {
        $target = $to ?? $issue?->status;
        $wasDone = $issue?->status?->isDone() ?? false;
        $given = ($data['resolution'] ?? null) ? Resolution::from($data['resolution']) : null;
        $duplicateOf = $data['duplicate_of'] ?? null;

        if (! $target?->isDone()) {
            if ($given || $duplicateOf) {
                $done = $project->statuses()->get()->filter->isDone()->pluck('name');
                throw ValidationException::withMessages(['resolution' => $done->isEmpty()
                    ? "{$project->key} has no Done status. A project Admin must add a column with a Done status before issues can be closed."
                    : 'Resolution applies to Done statuses. Move the issue to one of: '.$done->implode(', ').'.']);
            }

            return [$wasDone ? ['resolution' => null, 'resolved_at' => null] : [], null];
        }

        $original = null;
        if ($given === Resolution::Duplicate) {
            $original = $this->original($project, $issue, $actor, $duplicateOf);
        } elseif ($duplicateOf) {
            throw ValidationException::withMessages(['duplicate_of' => 'duplicate_of goes with the Duplicate resolution.']);
        }

        return match (true) {
            ! $wasDone => [['resolution' => ($given ?? Resolution::Done)->value, 'resolved_at' => now()], $original],
            // Still Done: only a new resolution changes, resolved_at stays.
            $given !== null => [['resolution' => $given->value], $original],
            default => [[], null],
        };
    }

    /**
     * The issue a Duplicate points at, found only among what $actor can open; unknown and inaccessible read the same.
     * An Issue (never from input: only ApprovalService::approve passes one) was already found as the request's owner,
     * so a decider who can't see it can still approve (2-D2).
     */
    private function original(Project $project, ?Issue $issue, User $actor, mixed $key): Issue
    {
        $hint = "Send duplicate_of with the original issue's key, e.g. {$project->key}-3.";
        if ($key instanceof Issue) {
            $original = $key;
        } elseif (! is_string($key) || trim($key) === '') {
            throw ValidationException::withMessages(['duplicate_of' => $hint]);
        } else {
            try {
                $original = $this->resolve($actor, $key);
            } catch (ValidationException) {
                throw ValidationException::withMessages(['duplicate_of' => "Issue \"{$key}\" was not found. {$hint}"]);
            }
        }
        if ($issue?->is($original)) {
            throw ValidationException::withMessages(['duplicate_of' => "An issue can't be a duplicate of itself."]);
        }

        return $original;
    }

    /**
     * "Close as Duplicate" makes a duplicates link (spec 7.5), after the commit: the insert share-locks the original's
     * row, which must not wait while this transaction holds the duplicate's row (2-R4: two issues closed as duplicates
     * of each other at once would deadlock).
     * shortcut: not atomic with the close; a failure after the commit (reported) leaves the Duplicate without its link
     * until links:reconcile-duplicates repairs it the same day, and Undo meanwhile puts it back as Done. Fold it into the
     * transaction if links get a lock order of their own.
     */
    private function linkDuplicate(Issue $issue, ?Issue $original, User $actor): void
    {
        if ($original) {
            DB::afterCommit(fn () => $this->links->ensureDuplicate($issue, $original, $actor));
        }
    }

    /**
     * 9-R7, 9-D2: [sent, parent] from `parent`, or `epic` naming a level 1 issue (`epic: null` clears only an Epic parent, I1). The parent is found among what $actor can
     * see in this workspace, so a hidden key reads like an unknown one. Its row is read again with a lock (9-R8): a retype
     * committed after this transaction's snapshot is seen, and none can commit until this one does.
     * shortcut: the type row itself is a plain read, so a type created or re-levelled after the snapshot and given to the
     * parent within that window is missed; read it with the row if type settings ever change levels often.
     *
     * @return array{0: bool, 1: ?Issue, 2: string} the key the input used
     */
    private function parentInput(User $actor, array $data, ?Issue $issue): array
    {
        $field = array_key_exists('epic', $data) ? 'epic' : 'parent';
        if (! array_key_exists($field, $data)) {
            return [false, null, $field];
        }
        if ($field === 'epic' && array_key_exists('parent', $data)) {
            throw ValidationException::withMessages(['epic' => 'Send parent only.']);
        }
        if ($data[$field] === null) {
            // I1: the legacy `epic: null` only unlinks an Epic; any other parent (an Initiative's, a Story's) is left alone.
            // withTrashed: an Epic in the trash is still the parent to clear (PR 94 review).
            $isEpic = $issue?->parent_id && Issue::withTrashed()->find($issue->parent_id)?->issueType->level === 1;

            return [$field === 'parent' || $isEpic, null, $field];
        }
        try {
            $parent = $this->resolve($actor, (string) $data[$field]);
        } catch (ValidationException) {
            throw ValidationException::withMessages([$field => "Issue \"{$data[$field]}\" was not found."]);
        }
        // Deleted since the lookup: the same not-found (PR 90).
        $locked = Issue::whereKey($parent->id)->lockForUpdate()->first(['issue_type_id'])
            ?? throw ValidationException::withMessages([$field => "Issue \"{$data[$field]}\" was not found."]);
        $parent->issue_type_id = $locked->issue_type_id;
        $parent->load('issueType');
        if ($field === 'epic' && $parent->issueType->level !== 1) {
            throw ValidationException::withMessages(['epic' => "{$parent->key} is ".self::a($parent->issueType->name).', not an epic.']);
        }

        return [true, $parent, $field];
    }

    /**
     * 9-R8 (PR 90): the issues a save of $issue with $data checks levels against, for the up-front id-ordered lock: the parent
     * the input names, and on a retype to another level its current parent and children (deleted ones too). Locking them
     * there, rather than after the issue row, keeps one order with a child's save naming this issue (child and parent by id).
     * An input that doesn't resolve adds nothing (resolveInput then refuses).
     *
     * @return list<int>
     */
    private function hierarchyLockIds(Issue $issue, User $actor, array $data): array
    {
        $ids = [];
        $key = $data['parent'] ?? $data['epic'] ?? null;
        try {
            is_string($key) && $ids[] = $this->resolve($actor, $key)->id;
            $type = isset($data['type']) ? $this->types->resolve($issue->loadMissing('project.workspace')->project->workspace, (string) $data['type']) : null;
        } catch (ValidationException) {
            $type = null;
        }
        if ($type && $type->level !== $issue->issueType->level) {
            array_push($ids, ...array_filter([$issue->parent_id]), ...Issue::withTrashed()->where('parent_id', $issue->id)->pluck('id'));
        }

        return $ids;
    }

    /**
     * 9-R6, 9-R7: the one level rule. A parent sits exactly one level up, in the same project unless it is at level 2 or
     * above; level −1 needs one. A retype keeps the parent and every child fitting, read with locks (9-R8). $sent: the input
     * named the parent (or null) under $field (`epic` for the alias); otherwise $issue keeps its own. Checked on create, on a retype or when the parent is sent,
     * so an old orphan stays editable. A refusal names only issues $actor can see (an Initiative's other projects may be hidden).
     */
    private function validateParent(User $actor, ?Issue $issue, IssueType $type, ?Issue $parent, Project $project, bool $sent, string $field = 'parent'): void
    {
        $retyped = $issue && $type->level !== $issue->issueType->level;
        if ($issue && ! $sent) {
            // The parent it keeps, deleted or not (restoring it brings the link back).
            $parent = $retyped && $issue->parent_id ? Issue::withTrashed()->with('project')->whereKey($issue->parent_id)->lockForUpdate()->first() : null;
        }
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        $names = fn (int $level) => $project->workspace->issueTypes()->level($level)->orderBy('id')->pluck('name');

        // Soft-deleted children count too: a restore brings them back under it.
        // Locking reads, so a child committed after this transaction's snapshot is seen (9-R8).
        if ($retyped && (($seen = $issue->children()->withTrashed()->visibleTo($actor)->lockForUpdate()->first()) || $issue->children()->withTrashed()->lockForUpdate()->exists())) {
            $fail('type', $seen
                ? "{$issue->key} has child issues at level ".self::level($seen->issueType->level).', so it must stay at level '.self::level($seen->issueType->level + 1).'.'
                : "{$issue->key} must stay at level ".self::level($issue->issueType->level).', so its child issues stay one level below it.');
        }

        if ($parent && $sent) {
            if ($issue && $parent->is($issue)) {
                $fail($field, 'An issue cannot be its own parent.');
            }
            if ($parent->project_id !== $project->id && $parent->issueType->level < 2) {
                $fail($field, "{$parent->key} is in another project. Only Initiatives can be parents across projects.");
            }
        }
        if ($parent && $parent->issueType->level !== $type->level + 1) {
            $is = "{$parent->key} is ".self::a($parent->issueType->name).' (level '.self::level($parent->issueType->level).')';
            match (true) {
                ! $sent => $fail($field, (Issue::withTrashed()->visibleTo($actor)->whereKey($parent->id)->exists()
                    ? "{$issue->key} is under {$parent->key} (".self::a($parent->issueType->name).', level '.self::level($parent->issueType->level).'), so its type'
                    : "{$issue->key} keeps its parent, so its type")
                    .' must be at level '.self::level($parent->issueType->level - 1).': '.$names($parent->issueType->level - 1)->implode(', ').'. Send parent with the type to move it.'),
                ($above = $names($type->level + 1))->isEmpty() => $fail($field, Str::plural($type->name)." can't have a parent."),
                $names($parent->issueType->level - 1)->isEmpty() => $fail($field, "{$is}. ".Str::plural($parent->issueType->name)." can't have child issues."),
                default => $fail($field, "{$is}. ".ucfirst(self::a($type->name))."'s parent must be at level ".self::level($type->level + 1).': '.$above->implode(', ').'.'),
            };
        }
        if ($type->level < 0 && ! $parent && (! $issue || $retyped || $sent)) {
            $fail($field, Str::plural($type->name).' need a parent. Send parent, or pick another type.');
        }
    }

    /** "a Story", "an Epic". */
    private static function a(string $name): string
    {
        return (preg_match('/^[aeiou]/i', $name) ? 'an ' : 'a ').$name;
    }

    /** A level as people read it: −1, not -1. */
    private static function level(int $level): string
    {
        return str_replace('-', '−', (string) $level);
    }

    private function resolveOpenSprintId(Project $project, string $ref): int
    {
        $sprints = $project->sprints()->orderBy('id')->get(['id', 'name', 'state']);
        $sprint = $sprints->first(fn ($s) => (string) $s->id === trim($ref) || strcasecmp($s->name, trim($ref)) === 0);
        $open = $sprints->where('state', '!=', SprintState::Completed);

        if (! $sprint || $sprint->state === SprintState::Completed) {
            $reason = $sprint ? "{$sprint->name} is completed" : "Unknown sprint \"{$ref}\"";
            $valid = $open->isEmpty() ? "{$project->key} has no open sprints; create one first" : 'Open sprints: '.$open->pluck('name')->implode(', ');
            throw ValidationException::withMessages(['sprint' => "{$reason}. {$valid}. Use null for the backlog."]);
        }

        return $sprint->id;
    }

    /**
     * 5-R14: someone deactivated in the workspace takes no new work. Two cases still resolve them: $issue's current assignee re-sent
     * unchanged, and an Undo ($restoring) putting back the assignee that $issue's last assignee change replaced (read from its
     * history, since the web Undo's data comes from the client). The error lists active members only.
     */
    private function resolveAssigneeId(Project $project, string $email, ?Issue $issue = null, bool $restoring = false): int
    {
        $normalized = strtolower(trim($email));
        if ($id = $project->activeMembers()->where('email', $normalized)->value('users.id')) {
            return $id;
        }

        $id = $project->members()->where('email', $normalized)->value('users.id');
        $replaced = fn () => strtolower($issue->activities()->whereNotNull('changes->assignee')->latest('id')->value('changes')['assignee']['from'] ?? '') === $normalized;
        if ($id && $issue && ($id === $issue->assignee_id || ($restoring && $replaced()))) {
            return $id;
        }

        $emails = $project->activeMembers()->orderBy('email')->limit(50)->pluck('email')->implode(', ');
        $why = $id ? "is deactivated in {$project->loadMissing('workspace')->workspace->name}" : "is not a member of {$project->key}";

        throw ValidationException::withMessages(['assignee' => "{$email} {$why}. Assign one of: {$emails}."]);
    }

    /**
     * 5-R13: the Team is, in order: a group on $project with that handle; $current (the issue's team) by its handle or name,
     * even after its group left the project or shares its name, so re-sending an unchanged field never fails; the one group on
     * $project with that name (case-insensitive). A name two of them share lists their handles; otherwise the error lists the
     * project's teams. Bulk edit calls it too.
     */
    public function resolveTeamId(Project $project, string $name, ?Group $current = null): int
    {
        $name = trim($name);
        $handle = strtolower(ltrim($name, '@'));
        $teams = Group::visibleIn($project)->orderBy('groups.name')->orderBy('groups.handle')->get();
        if ($team = $teams->firstWhere('handle', $handle)) {
            return $team->id;
        }
        if ($current && ($current->handle === $handle || Str::lower($current->name) === Str::lower($name))) {
            return $current->id;
        }
        $named = $teams->filter(fn (Group $g) => Str::lower($g->name) === Str::lower($name));
        $team = $named->count() === 1 ? $named->first() : null;
        if (! $team && $named->count() > 1) {
            throw ValidationException::withMessages(['group' => "More than one team on {$project->key} is named {$name}. Use its handle: ".$named->map(fn (Group $g) => "@{$g->handle}")->implode(', ').'.']);
        }

        if (! $team) {
            throw ValidationException::withMessages(['group' => "{$name} is not a team on {$project->key}. ".($teams->isEmpty()
                ? "{$project->key} has no teams yet; a project Admin adds groups in its settings."
                : 'Use one of: '.$teams->pluck('name')->unique()->implode(', ').'.')]);
        }

        return $team->id;
    }

    /** @return list<int> */
    private function resolveLabelIds(Project $project, array $names): array
    {
        $labels = $project->labels()->get(['id', 'name']);
        $byName = $labels->keyBy(fn ($l) => Str::lower($l->name));
        $missing = collect($names)->reject(fn ($n) => $byName->has(Str::lower(trim($n))));

        if ($missing->isNotEmpty()) {
            $valid = $labels->isEmpty() ? "{$project->key} has no labels yet" : "Labels in {$project->key}: ".$labels->pluck('name')->implode(', ');
            throw ValidationException::withMessages([
                'labels' => 'Unknown labels: '.$missing->implode(', ')."; {$valid}. Create a label first to use it.",
            ]);
        }

        return collect($names)->map(fn ($n) => $byName[Str::lower(trim($n))]->id)->unique()->values()->all();
    }

    /** Human-readable values used for activity diffs; update() shortens the description when it logs one. */
    private function snapshot(Issue $issue): array
    {
        return [
            'title' => $issue->title,
            'description' => $issue->description,
            'type' => $issue->issueType->name,
            'priority' => $issue->priority->value,
            'status' => $issue->status->name,
            'resolution' => $issue->resolution?->value,
            'assignee' => $issue->assignee?->email,
            'group' => $issue->group?->name,
            'labels' => $issue->labels->pluck('name')->sort()->values()->implode(', ') ?: null,
            'fix_versions' => $issue->fixVersions->pluck('name')->sort()->values()->implode(', ') ?: null,
            'affects_versions' => $issue->affectsVersions->pluck('name')->sort()->values()->implode(', ') ?: null,
            'story_points' => $issue->story_points,
            'estimate_hours' => $issue->estimate_hours,
            'due_date' => $issue->due_date?->format('Y-m-d'),
            'start_date' => $issue->start_date?->format('Y-m-d'),
            'parent' => $issue->parent?->key,
            'sprint' => $issue->sprint?->name,
        ];
    }
}
