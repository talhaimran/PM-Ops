<?php

namespace App\Services;

use App\Enums\SprintState;
use App\Events\ProjectChanged;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Policies\ProjectPolicy;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BacklogService
{
    /** shortcut: one capped query for all open sprints plus backlog; paginate sections if projects outgrow it. */
    public const LIMIT = 1000;

    public function __construct(private IssueService $issues, private RankService $ranks, private SprintService $sprints) {}

    /**
     * Open sprints (active first, then planned) with their issues, then unscheduled issues.
     * Epics and initiatives are hidden (9-D1); done issues are hidden from the backlog section. Everything is ordered by rank.
     *
     * @return array{sprints: Collection, backlog: Collection, truncated: bool}
     */
    public function backlog(Project $project): array
    {
        $sprints = $this->sprints->withStats($project->sprints()->getQuery(), $project)
            ->where('state', '!=', SprintState::Completed->value)
            ->orderByRaw('state = ? desc', [SprintState::Active->value])
            ->orderBy('id')
            ->get();

        $issues = $project->issues()
            ->onBoard()
            ->where(fn ($q) => $q->whereIn('sprint_id', $sprints->pluck('id'))
                ->orWhere(fn ($b) => $b->whereNull('sprint_id')->open()))
            ->with(['assignee', 'labels', 'parent', 'status'])
            ->orderBy('rank')
            ->limit(self::LIMIT + 1)
            ->get()
            ->each->setRelation('project', $project);

        $bySprint = $issues->take(self::LIMIT)->groupBy(fn ($i) => $i->sprint_id ?? 'backlog');

        return [
            'sprints' => $sprints->each(fn ($s) => $s->setRelation('issues', $bySprint->get($s->id, collect()))),
            'backlog' => $bySprint->get('backlog', collect()),
            'truncated' => $issues->count() > self::LIMIT,
        ];
    }

    /**
     * Rank an issue in the backlog or a sprint. $input: sprint? (name, or "backlog"), position?, after?
     * Moving between sections is logged through IssueService::update; reordering alone isn't. Only an Undo sends
     * `version` (UndoService::token), so only it is checked (spec 7.11, 1-D3).
     */
    public function rank(Issue $issue, User $actor, array $input, string $action = 'updated'): Issue
    {
        return DB::transaction(function () use ($issue, $actor, $input, $action) {
            // Checked under the project row, then the workspace row (shared): an archive or a suspension committed since the
            // request's checks is seen, and one that starts now waits; a rank-only move writes through no IssueService call.
            $project = Project::whereKey($issue->project_id)->lockForUpdate()->firstOrFail();
            ProjectPolicy::ensureWritable($project);
            EnsureWorkspaceWritable::lockShared($project->workspace_id);

            if (array_key_exists('sprint', $input)) {
                $target = $input['sprint'] === null || strcasecmp($input['sprint'], 'backlog') === 0 ? null : $input['sprint'];
                $issue = $this->issues->update($issue, $actor, ['sprint' => $target, ...Arr::only($input, ['version'])], $action);
            }
            $issue->loadMissing(IssueService::DISPLAY);

            $siblings = Issue::where('project_id', $issue->project_id)
                ->whereKeyNot($issue->id)
                ->onBoard()
                ->when(
                    $issue->sprint_id,
                    fn ($q, $id) => $q->where('sprint_id', $id),
                    fn ($q) => $q->whereNull('sprint_id')->open(),
                );

            $position = match (true) {
                isset($input['after']) => $this->ranks->positionAfter($issue, $siblings, $input['after'], $issue->sprint->name ?? 'the backlog'),
                isset($input['position']) => (int) $input['position'],
                default => PHP_INT_MAX,
            };

            $this->ranks->place($issue, $siblings, $position);
            // A move to another section is in the activity log (BroadcastChanges); reordering alone isn't.
            array_key_exists('sprint', $input) || ProjectChanged::about($issue->id, 'ranked');

            return $issue;
        });
    }
}
