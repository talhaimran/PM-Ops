<?php

namespace App\Services;

use App\Enums\IssueType;
use App\Events\ProjectChanged;
use App\Models\Column;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BoardService
{
    /** shortcut: one capped query for the whole board; paginate per column if projects outgrow it. */
    public const LIMIT = 500;

    public function __construct(private IssueService $issues, private RankService $ranks) {}

    /**
     * Columns in order, each with its non-epic issues sorted by rank; each card knows whether $viewer sees it blocked.
     *
     * @return array{columns: Collection, truncated: bool}
     */
    public function board(Project $project, array $filters, User $viewer): array
    {
        $issues = $this->issues
            ->filter($project->issues()->where('type', '!=', IssueType::Epic->value)->getQuery(), $filters, $viewer)
            ->withBlocked($viewer)
            ->withPr()
            ->with(['assignee', 'labels', 'parent', 'status'])
            ->orderBy('rank')
            ->limit(self::LIMIT + 1)
            ->get()
            ->each->setRelation('project', $project);

        $columns = $project->columns()->with('statuses')->get();
        $byColumn = $issues->take(self::LIMIT)->groupBy(fn ($issue) => $columns->first(fn ($column) => $column->statuses->contains($issue->status_id))?->id);

        return [
            'columns' => $columns->map(fn ($column) => $column->setRelation('issues', $byColumn->get($column->id, collect()))),
            'truncated' => $issues->count() > self::LIMIT,
        ];
    }

    /**
     * Move an issue to a status and/or a place in its column. $input: status?, resolution?, duplicate_of?, position?, after?
     * Status changes are logged through IssueService::update; reordering alone isn't logged. Moves don't check the
     * version (spec 7.11, 1-D3), except an Undo's, which sends `version` (UndoService::token).
     */
    public function move(Issue $issue, User $actor, array $input, string $action = 'updated'): Issue
    {
        return DB::transaction(function () use ($issue, $actor, $input, $action) {
            Project::whereKey($issue->project_id)->lockForUpdate()->first();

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
                ->where('type', '!=', IssueType::Epic->value);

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
