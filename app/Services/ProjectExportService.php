<?php

namespace App\Services;

use App\Enums\LinkType;
use App\Http\Resources\IssueResource;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\Project;
use App\Models\Status;
use App\Models\User;
use App\Models\Version;
use Closure;
use Generator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Spec 7.15, 5-R18: a project's full JSON export, streamed in chunks of `pm.export_chunk` issues. Only what $viewer may see:
 * non-deleted issues and comments, links whose other end is visible (by key), activity through Activity::visibleTo. Never
 * tokens, AI settings, agent run contents (B-D6), approval notes, saved filters or inbox items. People appear as
 * {name, email}; an agent as "{Owner}'s agent" next to its owner.
 * 6-R17: zip() wraps that JSON as `export.json` with each live attachment's file as `files/{KEY}/{id}-{name}`.
 */
class ProjectExportService
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /** Files added before the archive is closed and reopened: libzip keeps a handle per added file until close. */
    public int $reopenEvery = 200;

    public function __construct(private AttachmentService $attachments) {}

    /**
     * The export as a zip in a private temp file (the caller sends it and deletes it with deleteFileAfterSend); the temp
     * files are removed here if anything fails.
     * shortcut: needs temp disk the size of the project's files, the files must be on a local disk, and a client that drops
     * the download leaves the zip in the temp dir; stream it (zipstream), read other disks, or queue it with a sweep when
     * projects or Cloud get large.
     */
    public function zip(Project $project, User $viewer): string
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'pm-export');
        $jsonPath = tempnam(sys_get_temp_dir(), 'pm-export');
        try {
            $files = [];
            // fwrite can write part of a chunk (a full temp disk) without throwing: a short write fails the export.
            $out = fopen($jsonPath, 'wb') ?: throw new RuntimeException('Could not write the export file.');
            foreach ($this->stream($project, $viewer, function (Attachment $a) use (&$files) {
                $files[] = $a;
            }) as $part) {
                fwrite($out, $part) === strlen($part) || throw new RuntimeException('Could not write the export file.');
            }
            fclose($out) || throw new RuntimeException('Could not write the export file.');

            $zip = new ZipArchive;
            $zip->open($zipPath, ZipArchive::OVERWRITE) === true || throw new RuntimeException('Could not create the export file.');
            $zip->addFile($jsonPath, 'export.json') || throw new RuntimeException('Could not write the export file.');
            $added = 0;
            foreach ($files as $a) {
                // Read from the disk when the zip is closed, one file at a time (not held in memory). Only files found when
                // export.json listed them are here; one removed since then fails the export rather than dangle.
                $zip->addFile($this->attachments->path($a), self::entry($project, $a)) || throw new RuntimeException('Could not write the export file.');
                if (++$added % $this->reopenEvery === 0) {
                    $zip->close() && $zip->open($zipPath) === true || throw new RuntimeException('Could not write the export file.');
                }
            }
            $zip->close() || throw new RuntimeException('Could not write the export file.');

            return $zipPath;
        } catch (Throwable $e) {
            @unlink($zipPath);

            throw $e;
        } finally {
            @unlink($jsonPath);
        }
    }

    /** `files/{KEY}/{id}-{name}`: a cleaned display name (no "/" or "\", no leading dot), so no entry can climb out of files/. */
    private static function entry(Project $project, Attachment $a): string
    {
        return "files/{$project->key}/{$a->id}-".AttachmentService::cleanName($a->name);
    }

    /**
     * @param  ?Closure(Attachment): void  $onFile  told of each attachment listed, so zip() adds exactly those files
     * @return Generator<int, string> fragments that together are one JSON document
     */
    public function stream(Project $project, User $viewer, ?Closure $onFile = null): Generator
    {
        $head = json_encode($this->head($project), self::FLAGS);
        yield substr($head, 0, -1).',"issues":[';

        $statuses = Status::where('workspace_id', $project->workspace_id)->pluck('name', 'id');
        $sprints = $project->sprints()->pluck('name', 'id');
        $chunk = max(1, (int) config('pm.export_chunk'));
        $first = true;
        $query = $project->issues()->with(['status', 'assignee', 'group', 'reporter', 'labels', 'fixVersions', 'affectsVersions', 'parent.project', 'parent.parent', 'sprint']);
        foreach ($query->lazyById($chunk)->chunk($chunk) as $issues) {
            foreach ($this->issues($project, $viewer, $issues->collect(), $statuses, $sprints, $onFile) as $issue) {
                yield ($first ? '' : ',').json_encode($issue, self::FLAGS);
                $first = false;
            }
        }

        yield ']}';
    }

    private function head(Project $project): array
    {
        $project->loadMissing(['category', 'agentSettings', 'workspace']);
        $deactivated = DB::table('workspace_user')->where('workspace_id', $project->workspace_id)->whereNotNull('deactivated_at')->pluck('user_id')->flip();

        return [
            // shortcut: not a point-in-time snapshot (issues are read batch by batch, so an edit made during a long export can land
            // between batches, and the audit row counts issues when it started); a queued snapshot export in spec 10 Deferred fixes it.
            'exported_at' => now()->toIso8601String(),
            'project' => [
                'key' => $project->key, 'name' => $project->name, 'description' => $project->description,
                'agent_instructions' => $project->agentSettings?->instructions, 'category' => $project->category?->name,
                'archived_at' => $project->archived_at?->toIso8601String(),
            ],
            'columns' => $project->columns()->with('statuses')->get()->map(fn ($c) => [
                'name' => $c->name,
                'statuses' => $c->statuses->map(fn ($s) => ['name' => $s->name, 'category' => $s->category->value, 'color' => $s->color])->all(),
            ])->all(),
            'labels' => $project->labels()->get()->map(fn ($l) => ['name' => $l->name, 'color' => $l->color])->all(),
            // 11-R17: the workspace's field library, archived fields too; each issue holds its own values (every one it has).
            'custom_fields' => $project->workspace->customFields()->orderBy('id')->get()->map(fn ($f) => [
                'key' => $f->key, 'name' => $f->name, 'type' => $f->type->value, 'options' => collect($f->options)->pluck('name')->all(), 'help' => $f->help,
                'catalog' => $f->catalog, 'archived' => (bool) $f->archived_at,
            ])->all(),
            // 9-R14: the workspace's types; each issue names its own.
            'issue_types' => app(IssueTypeService::class)->options($project->workspace),
            'groups' => $project->groups()->orderBy('name')->get()->map(fn ($g) => ['name' => $g->name, 'handle' => $g->handle, 'role' => $g->pivot->role])->all(),
            // Everyone with a role here: direct_role is null when only a group gives it. Deactivated people stay, marked (5-D1).
            'members' => $project->members()->withPivot('direct_role')->orderBy('name')->get()->map(fn ($u) => [
                'name' => $u->name, 'email' => $u->email, 'role' => $u->pivot->role, 'direct_role' => $u->pivot->direct_role, 'deactivated' => $deactivated->has($u->id),
            ])->all(),
            'sprints' => $project->sprints()->orderBy('id')->get()->map(fn ($s) => [
                'name' => $s->name, 'goal' => $s->goal, 'state' => $s->state->value, 'start_date' => $s->start_date?->format('Y-m-d'), 'end_date' => $s->end_date?->format('Y-m-d'),
                'started_at' => $s->started_at?->toIso8601String(), 'completed_at' => $s->completed_at?->toIso8601String(),
            ])->all(),
            // Every version, issues or not (7.15, 8-R16); issues name theirs in fix_versions / affects_versions.
            'versions' => $project->versions()->with('notesPublishedBy:id,name,email')->orderBy('id')->get()->map(fn ($v) => [
                'name' => $v->name, 'description' => $v->description, 'status' => $v->status->value,
                'start_date' => $v->start_date?->format('Y-m-d'), 'release_date' => $v->release_date?->format('Y-m-d'),
                'released_at' => $v->released_at?->toIso8601String(), 'release_notes' => $v->release_notes,
                'release_notes_published_at' => $v->release_notes_published_at?->toIso8601String(),
                'release_notes_published_by' => ($p = $v->notesPublishedBy) ? ['name' => $p->name, 'email' => $p->email] : null,
            ])->all(),
        ];
    }

    /**
     * One chunk: every child read in one query per kind.
     * shortcut: a chunk holds all its issues' comments and history in memory, so very large comments on one chunk can exhaust
     * memory_limit (scan PR 70, LOW); move to the queued export in spec 10 Deferred when projects get that big.
     *
     * @param  Collection<int, Issue>  $issues
     * @return list<array<string, mixed>>
     */
    private function issues(Project $project, User $viewer, Collection $issues, Collection $statuses, Collection $sprints, ?Closure $onFile): array
    {
        $issues->each->setRelation('project', $project);
        IssueResource::seeParents($issues);
        $ids = $issues->pluck('id')->all();

        $comments = Comment::with('reactions')->whereIn('issue_id', $ids)->orderBy('id')->get();
        $activity = Activity::whereIn('issue_id', $ids)->visibleTo($viewer)->orderBy('id')->get();
        ActivityLogger::hideUnseenOriginals($activity, $viewer);
        $status = DB::table('issue_status_history')->whereIn('issue_id', $ids)->orderBy('id')->get();
        $estimates = DB::table('estimate_history')->whereIn('issue_id', $ids)->orderBy('id')->get();
        $scope = DB::table('sprint_scope_events')->whereIn('issue_id', $ids)->orderBy('id')->get();
        $joins = DB::table('issue_scope_events')->whereIn('issue_id', $ids)->orderBy('id')->get();
        // 10-R19 rows name a version (this project's) or a parent; a parent the viewer can't see stays null, never its key.
        $versionNames = Version::where('project_id', $project->id)->whereIn('id', $joins->where('scope', 'version')->pluck('scope_id'))->pluck('name', 'id');
        $parentKeys = Issue::visibleTo($viewer)->whereIn('issues.id', $joins->where('scope', 'parent')->pluck('scope_id'))->with('project:id,key')->get(['id', 'project_id', 'number'])
            ->mapWithKeys(fn (Issue $i) => [$i->id => $i->key]);
        $watchers = DB::table('issue_watchers')->join('users', 'users.id', '=', 'issue_watchers.user_id')->whereIn('issue_id', $ids)
            ->orderBy('users.email')->get(['issue_id', 'users.email'])->groupBy('issue_id');
        $links = $this->links($ids, $viewer);
        // Deleted attachments are left out by the model's scope (6-R17).
        $attachments = Attachment::whereIn('issue_id', $ids)->orderBy('id')->get();

        // Everyone named in this chunk, in two queries.
        $rows = collect([$comments, $comments->flatMap->reactions, $activity, $status, $estimates, $scope, $joins, $attachments])->flatten(1);
        $people = User::whereIn('id', $rows->pluck('user_id')->filter()->unique())->get(['id', 'name', 'email'])->keyBy('id');
        $agents = Agent::with('owner:id,name')->whereIn('id', $rows->pluck('agent_id')->filter()->unique())->get()->keyBy('id');
        $who = fn ($row) => [
            'by' => ($p = $people->get($row->user_id)) ? ['name' => $p->name, 'email' => $p->email] : null,
            'agent' => ($a = $agents->get($row->agent_id)) ? ActivityLogger::agentLabel($a) : null,
        ];
        $at = fn ($value) => $value ? now()->parse($value)->toIso8601String() : null;

        $attachments = $attachments->groupBy('issue_id');
        $comments = $comments->groupBy('issue_id');
        $activity = $activity->groupBy('issue_id');
        $status = $status->groupBy('issue_id');
        $estimates = $estimates->groupBy('issue_id');
        $scope = $scope->groupBy('issue_id');
        $joins = $joins->groupBy('issue_id');

        // The chunk's field values in a few queries, not per issue.
        $fieldValues = app(FieldValueService::class);
        $fieldValues->loadFor($issues);

        return $issues->map(fn (Issue $issue) => [
            ...(new IssueResource($issue))->resolve(),
            // The resource shows the live fields of its type; the export keeps every value (11-R17).
            'custom_fields' => (object) $fieldValues->all($issue),
            'links' => $links->get($issue->id, []),
            'watchers' => $watchers->get($issue->id, collect())->pluck('email')->all(),
            'attachments' => $attachments->get($issue->id, collect())->map(function (Attachment $a) use ($project, $who, $at, $onFile) {
                // A file missing from the disk keeps its details with `file: null`, so the manifest never names a file the zip lacks.
                $present = is_file($this->attachments->path($a));
                if ($present) {
                    $onFile && $onFile($a);
                } else {
                    Log::warning('An attachment file is missing from the export.', ['attachment' => $a->id, 'path' => $a->path]);
                }

                return ['id' => $a->id, 'name' => $a->name, 'mime' => $a->mime, 'size' => $a->size, ...$who($a), 'created_at' => $at($a->created_at),
                    'comment_id' => $a->comment_id, 'file' => $present ? self::entry($project, $a) : null];
            })->all(),
            'comments' => $comments->get($issue->id, collect())->map(fn ($c) => [
                'body' => $c->body, ...$who($c), 'created_at' => $at($c->created_at), 'updated_at' => $at($c->updated_at),
                'reactions' => $c->reactions->map(fn ($r) => ['emoji' => $r->emoji, ...$who($r)])->all(),
            ])->all(),
            // Not token_name or agent_run_id: run contents stay with their starter (B-D6).
            'activity' => $activity->get($issue->id, collect())->map(fn ($a) => [
                'action' => $a->action, 'changes' => $a->changes, 'via' => $a->via, ...$who($a), 'created_at' => $at($a->created_at),
            ])->all(),
            'status_history' => $status->get($issue->id, collect())->map(fn ($h) => [
                'from' => $statuses->get($h->from_status_id), 'to' => $statuses->get($h->to_status_id), 'to_category' => $h->to_category, 'resolution' => $h->resolution,
                ...$who($h), 'via' => $h->via, 'created_at' => $at($h->created_at),
            ])->all(),
            'sprint_scope_events' => $scope->get($issue->id, collect())->map(fn ($e) => [
                'sprint' => $sprints->get($e->sprint_id), 'event' => $e->event, 'estimate' => $e->estimate, 'estimate_hours' => $e->estimate_hours === null ? null : (float) $e->estimate_hours, ...$who($e), 'via' => $e->via, 'created_at' => $at($e->created_at),
            ])->all(),
            'scope_events' => $joins->get($issue->id, collect())->map(fn ($e) => [
                'scope' => $e->scope, 'target' => $e->scope === 'version' ? $versionNames->get($e->scope_id) : $parentKeys->get($e->scope_id), 'event' => $e->event,
                ...$who($e), 'via' => $e->via, 'created_at' => $at($e->created_at),
            ])->all(),
            'estimate_history' => $estimates->get($issue->id, collect())->map(fn ($e) => [
                // 10-R4: the unit the value is in; decimal columns read as strings, so they go out as numbers.
                'unit' => $e->unit, 'from' => $e->from_estimate === null ? null : (float) $e->from_estimate, 'to' => $e->to_estimate === null ? null : (float) $e->to_estimate, ...$who($e), 'via' => $e->via, 'created_at' => $at($e->created_at),
            ])->all(),
        ])->all();
    }

    /**
     * Each issue's links as read from it ("is blocked by"), the other end by key, only where $viewer can see it (2-D2).
     *
     * @param  list<int>  $ids
     * @return Collection<int, list<array{type: string, issue: string}>>
     */
    private function links(array $ids, User $viewer): Collection
    {
        $rows = IssueLink::whereIn('source_issue_id', $ids)->orWhereIn('target_issue_id', $ids)->orderBy('id')->get();
        $others = $rows->flatMap(fn ($l) => [$l->source_issue_id, $l->target_issue_id])->unique()->values();
        $keys = Issue::visibleTo($viewer)->whereIn('issues.id', $others)->with('project:id,key')->get(['id', 'project_id', 'number'])
            ->mapWithKeys(fn (Issue $i) => [$i->id => $i->key]);
        $in = array_flip($ids);

        $out = [];
        foreach ($rows as $link) {
            /** @var LinkType $type */
            $type = $link->type;
            if (isset($in[$link->source_issue_id]) && $keys->has($link->target_issue_id)) {
                $out[$link->source_issue_id][] = ['type' => $type->value, 'issue' => $keys[$link->target_issue_id]];
            }
            if (isset($in[$link->target_issue_id]) && $keys->has($link->source_issue_id)) {
                $out[$link->target_issue_id][] = ['type' => $type->reverse(), 'issue' => $keys[$link->source_issue_id]];
            }
        }

        return collect($out);
    }
}
