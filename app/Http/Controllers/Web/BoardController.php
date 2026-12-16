<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\PresentsIssue;
use App\Http\Requests\Board\BoardFilterRequest;
use App\Http\Requests\Board\BoardPreferenceRequest;
use App\Http\Requests\Board\ColumnRequest;
use App\Http\Requests\Board\DeleteColumnRequest;
use App\Http\Requests\Board\MoveIssueRequest;
use App\Http\Requests\Board\WipLimitRequest;
use App\Http\Resources\BoardResource;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\SprintResource;
use App\Models\BoardPreference;
use App\Models\Column;
use App\Models\Project;
use App\Services\BoardService;
use App\Services\ColumnService;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\SavedFilterService;
use App\Services\SprintService;
use App\Services\UndoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class BoardController extends Controller
{
    use PresentsIssue;

    public function __construct(
        private ProjectService $projects,
        private IssueService $issues,
        private BoardService $board,
        private ColumnService $columns,
        private SprintService $sprints,
        private UndoService $undo,
        private FilterService $filters,
        private SavedFilterService $saved,
    ) {}

    public function show(BoardFilterRequest $request, Project $project): Response
    {
        Gate::authorize('view', $project);
        $filters = array_filter($request->validated());
        $sprint = $this->sprints->active($project);
        $preference = BoardPreference::firstWhere(['user_id' => $request->user()->id, 'project_id' => $project->id]) ?? new BoardPreference;

        return Inertia::render('Projects/Board', [
            'peek' => $this->peek($request),
            'project' => (new ProjectResource($project))->resolve(),
            'board' => (new BoardResource($this->board->board($project, $filters, $request->user(), $preference->swimlanes)))->resolve(),
            'preferences' => ['swimlanes' => $preference->swimlanes, 'density' => $preference->density],
            'active_sprint' => $sprint ? (new SprintResource($sprint))->resolve() : null,
            'filter' => (object) $this->filters->normalize($filters, $request->user()),
            'filter_options' => $this->filters->options($request->user(), $project),
            'options' => $this->projects->issueOptions($project),
            'can' => ['contribute' => $request->user()->can('contribute', $project), 'manage' => $request->user()->can('manage', $project)],
            ...$this->saved->forPage($request->user(), $project),
        ]);
    }

    public function move(MoveIssueRequest $request, string $key): RedirectResponse
    {
        $issue = $this->issues->resolve($request->user(), $key);
        Gate::authorize('update', $issue);
        $undoOf = $request->validate(['undo_of' => ['nullable', 'integer', 'min:1']])['undo_of'] ?? null;

        if ($undoOf) {
            // undo_of is the version right after the change; if the issue changed since, IssueService refuses it.
            $this->board->move($issue, $request->user(), [...$request->validated(), 'version' => (int) $undoOf], 'undid');

            return back();
        }

        $before = $this->undo->forMove($issue, $request->user());
        $issue = $this->board->move($issue, $request->user(), $request->validated());

        return back()->with('undo', [
            'message' => $before['status'] === $issue->status->name ? "{$issue->key} moved" : "{$issue->key} moved to {$issue->status->name}",
            'method' => 'post',
            'url' => route('issues.move', $issue->key),
            'data' => [...$before, 'undo_of' => $this->undo->token($issue)],
        ]);
    }

    /** 10-R11: the person's own board view; viewers too. */
    public function savePreferences(BoardPreferenceRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('view', $project);
        $this->board->savePreferences($project, $request->user(), $request->validated());

        return back();
    }

    /** 10-R10: project Admins, from the board's column menu. */
    public function updateWipLimit(WipLimitRequest $request, Project $project, Column $column): RedirectResponse
    {
        Gate::authorize('manage', $project);
        $this->board->setWipLimit($column, $request->user(), $request->validated('limit'));

        return back();
    }

    public function storeColumn(ColumnRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('manage', $project);
        $this->columns->create($project, $request->user(), $request->validated());

        return back();
    }

    public function updateColumn(ColumnRequest $request, Project $project, Column $column): RedirectResponse
    {
        Gate::authorize('manage', $project);
        $this->columns->update($column->setRelation('project', $project), $request->validated());

        return back();
    }

    public function destroyColumn(DeleteColumnRequest $request, Project $project, Column $column): RedirectResponse
    {
        Gate::authorize('removeColumn', $project);
        $this->columns->delete($column->setRelation('project', $project), $request->validated('move_issues_to'), $request->user());

        return back();
    }
}
