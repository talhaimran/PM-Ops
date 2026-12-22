<?php

namespace App\Services;

use App\Enums\IssuePriority;
use App\Enums\SprintState;
use App\Enums\StatusCategory;
use App\Events\ProjectChanged;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\BoardPreference;
use App\Models\Column;
use App\Models\ColumnWipLimit;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Project;
use App\Models\Status;
use App\Models\User;
use App\Policies\ProjectPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BoardService
{
    /** shortcut: one capped query for the whole board; paginate per column if projects outgrow it. */
    public const LIMIT = 500;

    public function __construct(private IssueService $issues, private RankService $ranks, private AuditLogger $audit, private CurrentWorkspace $current, private FieldValueService $fieldValues) {}

    /**
     * Columns in order, each with its level 0 and −1 issues (9-D1) sorted by rank; each card knows whether $viewer sees it blocked.
     * 10-R9: Done-category issues past the cutoff are left out and counted per column (`cleared`, after the same filters).
     * 10-R10: each column's limit and `wip_count` (its board issues, unfiltered, not cleared). 10-R11: with $swimlanes
     * other than none, `lanes` lists the lanes in order and each issue gets a `lane` attribute.
     *
     * @return array{columns: Collection, truncated: bool, lanes: ?list<array{key: string, name: string}>}
     */
    public function board(Project $project, array $filters, User $viewer, string $swimlanes = 'none'): array
    {
        $base = fn () => $this->issues->filter($project->issues()->onBoard()->getQuery(), $filters, $viewer);
        $cutoff = self::cutoff($project);
        $issues = $base()
            ->tap(fn ($q) => self::notCleared($q, $cutoff))
            ->withBlocked($viewer)
            ->withPr()
            ->with(['assignee', 'labels', 'parent', 'status'])
            ->orderBy('rank')
            ->limit(self::LIMIT + 1)
            ->get()
            ->each->setRelation('project', $project);
        // 11-R15: each card's on_card fields with a value, loaded for the whole board at once.
        $issues->loadMissing('issueType.fields');
        $this->fieldValues->loadFor($issues, $issues->flatMap(fn (Issue $i) => $i->issueType->fields->where('on_card', true)->pluck('custom_field_id'))->unique()->values()->all());
        $issues->each(fn (Issue $i) => $i->setAttribute('card_fields', $this->fieldValues->cardFields($i)));
        $cleared = $cutoff ? $base()->tap(fn ($q) => self::cleared($q, $cutoff))->reorder()->groupBy('issues.status_id')->selectRaw('issues.status_id, count(*) as n')->pluck('n', 'status_id') : collect();

        $columns = $project->columns()->with(['statuses', 'wipLimit'])->get();
        $wip = $columns->contains(fn ($c) => $c->wipLimit) ? $this->wipCounts($project, $cutoff) : collect();
        $byColumn = $issues->take(self::LIMIT)->groupBy(fn ($issue) => $columns->first(fn ($column) => $column->statuses->contains($issue->status_id))?->id);
        $lanes = $swimlanes === 'none' ? null : $this->lanes($issues->take(self::LIMIT), $swimlanes, $viewer);

        return [
            'columns' => $columns->map(fn ($column) => $column->setRelation('issues', $byColumn->get($column->id, collect()))->forceFill([
                'cleared' => (int) $column->statuses->sum(fn ($s) => $cleared[$s->id] ?? 0),
                'wip_count' => $column->wipLimit ? (int) $column->statuses->sum(fn ($s) => $wip[$s->id] ?? 0) : null,
            ])),
            'truncated' => $issues->count() > self::LIMIT,
            'lanes' => $lanes,
        ];
    }

    /** 10-R10: board issues per status that count toward a WIP limit (level 0/−1, live, not cleared), with no filter. */
    private function wipCounts(Project $project, ?CarbonImmutable $cutoff): Collection
    {
        return Issue::where('project_id', $project->id)->onBoard()->tap(fn ($q) => self::notCleared($q, $cutoff))
            ->groupBy('status_id')->selectRaw('status_id, count(*) as n')->pluck('n', 'status_id');
    }

    /**
     * 10-R11: sets each issue's `lane` and returns the lanes in order, "Unassigned" / "No epic" last. An epic lane is the
     * nearest level 1 ancestor the viewer can see (live); anything else goes to "No epic".
     *
     * @param  Collection<int, Issue>  $issues
     * @return list<array{key: string, name: string}>
     */
    private function lanes(Collection $issues, string $swimlanes, User $viewer): array
    {
        if ($swimlanes === 'priority') {
            $issues->each(fn (Issue $i) => $i->setAttribute('lane', "priority:{$i->priority->value}"));
            $used = $issues->pluck('priority')->unique();

            return collect(array_reverse(IssuePriority::cases()))->filter(fn ($p) => $used->contains($p))
                ->map(fn ($p) => ['key' => "priority:{$p->value}", 'name' => ucfirst($p->value)])->values()->all();
        }
        if ($swimlanes === 'assignee') {
            $issues->each(fn (Issue $i) => $i->setAttribute('lane', 'assignee:'.($i->assignee_id ?? 'none')));
            $people = $issues->pluck('assignee')->filter()->unique('id')->sortBy(fn (User $u) => [mb_strtolower($u->name), $u->id])
                ->map(fn (User $u) => ['key' => "assignee:{$u->id}", 'name' => $u->name])->values();

            return [...$people, ...($issues->contains(fn ($i) => ! $i->assignee_id) ? [['key' => 'assignee:none', 'name' => 'Unassigned']] : [])];
        }

        // Levels follow the parent rule (9-R8): a level 0 issue's parent is level 1, a level −1 issue's grandparent is.
        $ancestor = fn (Issue $i) => $i->issueType->level < 0 ? $i->parent?->parent_id : $i->parent_id;
        $epics = Issue::visibleTo($viewer)->whereIn('issues.id', $issues->map($ancestor)->filter()->unique()->values())
            ->whereIn('issues.issue_type_id', IssueType::where('level', 1)->select('id'))
            ->with('project:id,key')->orderBy('rank')->orderBy('issues.id')->get(['issues.id', 'issues.project_id', 'issues.number', 'issues.title', 'issues.rank', 'issues.issue_type_id']);
        $issues->each(fn (Issue $i) => $i->setAttribute('lane', 'epic:'.($epics->contains('id', $ancestor($i)) ? $ancestor($i) : 'none')));
        $used = $issues->pluck('lane')->unique();

        return [
            ...$epics->filter(fn ($e) => $used->contains("epic:{$e->id}"))->map(fn ($e) => ['key' => "epic:{$e->id}", 'name' => "{$e->key} {$e->title}"])->values(),
            ...($used->contains('epic:none') ? [['key' => 'epic:none', 'name' => 'No epic']] : []),
        ];
    }

    /**
     * 10-R9: when Done issues leave the board. Sprints on: the latest completed sprint's end (none completed: nothing is
     * cleared); off: done_clear_days ago. shortcut: UTC days, switch to the viewer's timezone when users get one.
     */
    public static function cutoff(Project $project): ?CarbonImmutable
    {
        if (! $project->sprints_enabled) {
            return CarbonImmutable::now()->subDays($project->done_clear_days);
        }
        $last = $project->sprints()->where('state', SprintState::Completed)->max('completed_at');

        return $last ? CarbonImmutable::parse($last) : null;
    }

    /** 10-R9: keeps what is still on the board ($cutoff from cutoff(), read once per call site). A read filter only: search, lists, reports and exports never use it. */
    public static function notCleared(Builder $query, ?CarbonImmutable $cutoff): void
    {
        if ($cutoff) {
            $query->where(fn ($q) => $q->whereNotIn('issues.status_id', self::doneStatuses())->orWhereRaw('coalesce(issues.resolved_at, issues.updated_at) >= ?', [$cutoff]));
        }
    }

    /** The other side of notCleared(); only called when there is a cutoff. */
    private static function cleared(Builder $query, CarbonImmutable $cutoff): void
    {
        $query->whereIn('issues.status_id', self::doneStatuses())->whereRaw('coalesce(issues.resolved_at, issues.updated_at) < ?', [$cutoff]);
    }

    /**
     * 10-R9 for lists (`cleared` filter): board issues each project's board has cleared (true) or not (false), using
     * cutoff()'s rule in SQL so it works across projects. shortcut: a subquery over every Done board issue in the
     * workspace, add a column or an index on resolved_at when lists get slow.
     */
    public static function filterCleared(Builder $query, bool $cleared): void
    {
        $cutoff = 'case when p.sprints_enabled then (select max(s.completed_at) from sprints s where s.project_id = i.project_id and s.state = ?)'
            .' else date_sub(?, interval p.done_clear_days day) end';
        $ids = DB::table('issues', 'i')->join('projects as p', 'p.id', '=', 'i.project_id')
            ->whereIn('i.issue_type_id', IssueType::where('level', '<', 1)->select('id'))
            ->whereIn('i.status_id', self::doneStatuses())
            ->whereRaw("coalesce(i.resolved_at, i.updated_at) < {$cutoff}", [SprintState::Completed->value, CarbonImmutable::now()])
            ->select('i.id');
        $cleared ? $query->whereIn('issues.id', $ids) : $query->whereNotIn('issues.id', $ids);
    }

    private static function doneStatuses(): Builder
    {
        return Status::where('category', StatusCategory::Done)->select('id');
    }

    /**
     * 10-R10: set or clear (null) $column's WIP limit. Project row, then the limit row (10-R18). Audited as a planning change.
     * Callers authorize (`manage`, people only).
     */
    public function setWipLimit(Column $column, User $actor, ?int $limit): void
    {
        DB::transaction(function () use ($column, $actor, $limit) {
            $project = Project::whereKey($column->project_id)->lockForUpdate()->firstOrFail();
            ProjectPolicy::ensureWritable($project);
            // Re-read under the project lock (column deletes take it too): one deleted meanwhile is a 404, not a foreign key error.
            if (! Column::whereKey($column->id)->where('project_id', $project->id)->exists()) {
                throw ValidationException::withMessages(['column' => "Column \"{$column->name}\" was not found in {$project->key}. Columns: ".$project->columns()->pluck('name')->implode(', ').'.'])->status(404);
            }
            $row = ColumnWipLimit::where('column_id', $column->id)->lockForUpdate()->first();
            if ($row?->limit === $limit) {
                return;
            }
            $limit === null ? $row->delete() : ColumnWipLimit::updateOrCreate(['column_id' => $column->id], ['limit' => $limit]);
            $this->audit->log('project.planning_changed', $project, ['wip_limit' => ['column' => $column->name, 'from' => $row?->limit, 'to' => $limit]], $this->current->get(), $actor);
        });
    }

    /** 10-R11: $user's board view of $project (defaults when they never chose). */
    public function preferences(Project $project, User $user): BoardPreference
    {
        return BoardPreference::firstWhere(['user_id' => $user->id, 'project_id' => $project->id]) ?? new BoardPreference;
    }

    /** 10-R11: $user's swimlanes and density on $project's board (only the keys given change). */
    public function savePreferences(Project $project, User $user, array $data): BoardPreference
    {
        $data = Arr::only($data, ['swimlanes', 'density']);
        // One row per person and project; upsert, so two saves at once don't trip the unique key.
        BoardPreference::upsert([['user_id' => $user->id, 'project_id' => $project->id, 'swimlanes' => 'none', 'density' => null, ...$data, 'created_at' => now(), 'updated_at' => now()]],
            ['user_id', 'project_id'], [...array_keys($data), 'updated_at']);

        return BoardPreference::where(['user_id' => $user->id, 'project_id' => $project->id])->sole();
    }

    /**
     * Move an issue to a status and/or a place in its column. $input: status?, resolution?, duplicate_of?, position?, after?
     * Status changes are logged through IssueService::update; reordering alone isn't logged. Moves don't check the
     * version (spec 7.11, 1-D3), except an Undo's, which sends `version` (UndoService::token).
     */
    public function move(Issue $issue, User $actor, array $input, string $action = 'updated'): Issue
    {
        return DB::transaction(function () use ($issue, $actor, $input, $action) {
            // Checked under the project row, then the workspace row (shared): an archive or a suspension committed since the
            // request's checks is seen, and one that starts now waits; a rank-only move writes through no IssueService call.
            $project = Project::whereKey($issue->project_id)->lockForUpdate()->firstOrFail();
            ProjectPolicy::ensureWritable($project);
            EnsureWorkspaceWritable::lockShared($project->workspace_id);

            if (isset($input['status']) || isset($input['resolution']) || isset($input['duplicate_of'])) {
                // confirm: 2-D4, the move goes ahead although the issue is blocked (IssueService::update asks).
                $issue = $this->issues->update($issue, $actor, Arr::only($input, ['status', 'reason', 'resolution', 'duplicate_of', 'version', 'confirm']), $action);
            }
            // An agent's move to Done waits for a person (A2): the issue stays where it was.
            if ($issue->heldApproval) {
                return $issue;
            }
            $issue->loadMissing(IssueService::DISPLAY);

            $column = self::columnOf($issue);
            $siblings = Issue::where('project_id', $issue->project_id)
                ->whereIn('status_id', $column->statuses->modelKeys())
                ->whereKeyNot($issue->id)
                ->onBoard();

            $position = match (true) {
                isset($input['after']) => $this->ranks->positionAfter($issue, $siblings, $input['after'], $column->name),
                isset($input['position']) => (int) $input['position'],
                default => PHP_INT_MAX,
            };

            $this->ranks->place($issue, $siblings, $position);
            // A move to another status is in the activity log (BroadcastChanges); reordering alone isn't.
            isset($input['status']) || isset($input['resolution']) || isset($input['duplicate_of']) || ProjectChanged::about($issue->id, 'ranked');

            return $issue;
        });
    }

    /** The column of $issue's project that shows its status, with that column's statuses. */
    public static function columnOf(Issue $issue): Column
    {
        return $issue->project->columns()->whereRelation('statuses', 'statuses.id', $issue->status_id)->with('statuses')->firstOrFail();
    }
}
