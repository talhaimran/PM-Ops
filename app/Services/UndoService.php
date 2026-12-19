<?php

namespace App\Services;

use App\Enums\Resolution;
use App\Models\Attachment;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Support\Arr;

/**
 * Undo for the web UI (spec 5.1): a new change in the opposite direction through the same services.
 * The toast sends back the request data built here, plus `undo_of`: the issue's version after the change (token()).
 */
class UndoService
{
    public function __construct(private LinkService $links, private FieldValueService $fieldValues) {}

    /**
     * The marker an undo carries: the issue's version right after the change. The undo sends it back as the version it
     * read (spec 5.1, 7.11), so IssueService stops it with "Can't undo: …" (EditConflict) if the issue changed since;
     * a rank-only reorder doesn't change the version, so it never blocks an undo.
     */
    public function token(Issue $issue): int
    {
        return $issue->version;
    }

    /**
     * What an Undo of issues.update carries besides undo_of: an HMAC of the workspace, the issue, its version right after the change
     * ($version, default now), the person and the exact $data the Undo sends back (without version, undo_of and undo_sig), so
     * neither a hand-made undo_of nor another change's signature is an Undo.
     */
    public function signature(Issue $issue, User $user, array $data, ?int $version = null): string
    {
        $workspaceId = $issue->project()->value('workspace_id');
        $payload = json_encode(self::canonical(Arr::except($data, ['version', 'undo_of', 'undo_sig'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash_hmac('sha256', "{$workspaceId}|{$issue->id}|".($version ?? $issue->version)."|{$user->id}|{$payload}", (string) config('app.key'));
    }

    /**
     * 6-R12: what the Undo of an attachment delete carries: signature() over the attachment, its issue, this person and the
     * moment it was deleted, so only that delete's toast restores it (not a hand-made request, nor an older toast after a
     * later delete).
     * shortcut: deleted_at has whole-second precision, so a delete-Undo-delete in one second reuses the first toast (same
     * person only); add a per-delete nonce or microsecond deleted_at if that matters.
     */
    public function attachmentSignature(Attachment $attachment, User $user): string
    {
        return $this->signature($attachment->issue, $user, ['attachment' => $attachment->id], (int) $attachment->deleted_at?->getTimestamp());
    }

    /**
     * The same form for the flash data and what the browser sends back as JSON: keys sorted, list order kept, scalars as trimmed
     * strings and '' as null (the TrimStrings and ConvertEmptyStringsToNull middleware do that to the request).
     */
    private static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_map(self::canonical(...), $value);
            array_is_list($value) || ksort($value);

            return $value;
        }
        $value = is_bool($value) ? (int) $value : $value;

        return $value === null || trim((string) $value) === '' ? null : trim((string) $value);
    }

    /**
     * Request data that puts $fields back to what they are on $issue now, in the shared input shape.
     * Call it before the update.
     * shortcut: undoing a due-date change restores only this issue, not the successors it shifted; carry the shifted
     * keys and dates in the undo data if people expect a full revert.
     *
     * 11-R12: `custom_fields` puts back every value the issue has now plus null for each of $customRefs it lacks (the keys
     * the change sent); a `type` change takes the values with it, as a retype may drop them.
     *
     * @param  list<string>  $fields
     * @param  list<string>  $customRefs
     * @return array<string, mixed>
     */
    public function forUpdate(Issue $issue, array $fields, User $viewer, array $customRefs = []): array
    {
        $issue->loadMissing(IssueService::DISPLAY);

        $current = [
            'title' => $issue->title,
            'description' => $issue->description,
            'type' => $issue->issueType->name,
            'priority' => $issue->priority->value,
            'status' => $issue->status->name,
            'resolution' => $issue->resolution?->value,
            'assignee' => $issue->assignee?->email,
            // The handle: unique in the workspace, where two groups may share a name.
            'group' => $issue->group?->handle,
            'labels' => $issue->labels->pluck('name')->values()->all(),
            'fix_versions' => $issue->fixVersions->pluck('name')->values()->all(),
            'affects_versions' => $issue->affectsVersions->pluck('name')->values()->all(),
            'story_points' => $issue->story_points,
            'estimate_hours' => $issue->estimate_hours,
            'start_date' => $issue->start_date?->format('Y-m-d'),
            'due_date' => $issue->due_date?->format('Y-m-d'),
            // 9-R14: the parent by key (an Initiative may be in another project); `epic` is never sent back.
            'parent' => $issue->parent?->key,
            'sprint' => $issue->sprint?->name,
        ];

        // F1: a parent in a project the viewer can't see is left out (so Undo leaves it alone), never named.
        if ($issue->parent && $issue->parent->project_id !== $issue->project_id && ! Issue::visibleTo($viewer)->whereKey($issue->parent_id)->exists()) {
            unset($current['parent']);
        }

        if (array_intersect(['custom_fields', 'type'], $fields)) {
            $current['custom_fields'] = $this->fieldValues->input($issue, refs: $customRefs);
            $fields[] = 'custom_fields';
        }

        // 10-R2: an `estimate` edit is put back through the column it wrote, so a later unit switch can't send it to the other one.
        $fields = array_map(fn ($f) => $f === 'estimate' ? $issue->project->estimateColumn() : $f, $fields);
        // A status change takes the resolution with it: reopening clears it, so the undo must say what it was.
        $data = array_intersect_key($current, array_flip(in_array('status', $fields, true) ? [...$fields, 'resolution'] : $fields));

        return isset($data['resolution']) ? [...$data, ...$this->resolution($issue, $viewer)] : $data;
    }

    /**
     * Request data for the move endpoint that returns the issue to its status and place. Call it before the move.
     *
     * @return array<string, mixed>
     */
    public function forMove(Issue $issue, User $viewer): array
    {
        $issue->loadMissing(IssueService::DISPLAY);
        $previous = Issue::where('project_id', $issue->project_id)
            ->whereIn('status_id', BoardService::columnOf($issue)->statuses->modelKeys())
            ->when($issue->issueType->level < 1, fn ($q) => $q->onBoard())
            ->where('rank', '<', $issue->rank)
            ->orderByDesc('rank')
            ->first();

        return ['status' => $issue->status->name, ...$this->resolution($issue, $viewer)] + ($previous ? ['after' => "{$issue->project->key}-{$previous->number}"] : ['position' => 0]);
    }

    /**
     * Request data for the rank endpoint that returns the issue to its sprint (or the backlog) and place. Call it before the move.
     *
     * @return array<string, mixed>
     */
    public function forRank(Issue $issue): array
    {
        $issue->loadMissing(IssueService::DISPLAY);
        // The same neighbours BacklogService::rank places against: the sprint's issues, or the open backlog.
        $previous = Issue::where('project_id', $issue->project_id)
            ->onBoard()
            ->when(
                $issue->sprint_id,
                fn ($q, $id) => $q->where('sprint_id', $id),
                fn ($q) => $q->whereNull('sprint_id')->open(),
            )
            ->where('rank', '<', $issue->rank)
            ->orderByDesc('rank')
            ->first();

        return ['sprint' => $issue->sprint?->name ?? 'backlog'] + ($previous ? ['after' => "{$issue->project->key}-{$previous->number}"] : ['position' => 0]);
    }

    /** The resolution to put back, and for a Duplicate the original it points at (2-R10: from its duplicates link). */
    private function resolution(Issue $issue, User $viewer): array
    {
        if (! $issue->resolution) {
            return [];
        }
        if ($issue->resolution !== Resolution::Duplicate) {
            return ['resolution' => $issue->resolution->value];
        }
        $original = $this->links->original($issue, $viewer);

        // No link $viewer can see (its original was purged or is hidden, 2-D2, or the step 2 migration couldn't find it):
        // put it back as Done rather than fail or name it.
        return $original ? ['resolution' => Resolution::Duplicate->value, 'duplicate_of' => $original->key] : ['resolution' => Resolution::Done->value];
    }
}
