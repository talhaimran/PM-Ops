<?php

namespace App\Http\Controllers\Web;

use App\Enums\ProjectRole;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\PresentsIssue;
use App\Http\Requests\Board\BoardFilterRequest;
use App\Http\Requests\Lists\IssueListRequest;
use App\Http\Resources\ApprovalRequestResource;
use App\Http\Resources\IssueResource;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Services\AiSettingsService;
use App\Services\ApprovalService;
use App\Services\CurrentWorkspace;
use App\Services\DashboardService;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\SavedFilterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class IssueListController extends Controller
{
    use PresentsIssue;

    public function __construct(private ProjectService $projects, private IssueService $issues, private DashboardService $dashboard, private CurrentWorkspace $current, private FilterService $filters, private SavedFilterService $saved) {}

    public function index(IssueListRequest $request, Project $project): Response
    {
        Gate::authorize('view', $project);
        $params = array_filter($request->validated(), fn ($v) => $v !== null && $v !== '');

        return Inertia::render('Projects/Issues', [
            'peek' => $this->peek($request),
            'project' => (new ProjectResource($project))->resolve(),
            'issues' => IssueResource::collection($this->issues->list($request->user(), $project, $params))->response()->getData(true),
            'filter' => (object) $this->filters->normalize($params, $request->user()),
            'sort' => $params['sort'] ?? null,
            'filter_options' => $this->filters->options($request->user(), $project),
            'sorts' => IssueService::SORTS,
            'options' => $this->projects->issueOptions($project),
            'can' => ['contribute' => $request->user()->can('contribute', $project)],
            ...$this->saved->forPage($request->user(), $project),
        ]);
    }

    public function search(IssueListRequest $request): Response|RedirectResponse
    {
        $go = $request->boolean('go');
        $params = array_filter(Arr::except($request->validated(), 'go'), fn ($v) => $v !== null && $v !== '');
        $q = trim($params['q'] ?? '');

        // From the layout's search box only (not the filter bar, which searches as you type): an exact key the user can see goes straight to the issue.
        if ($go && preg_match('/^[A-Za-z][A-Za-z0-9]{1,9}-\d+$/', $q)) {
            try {
                return redirect()->route('issues.show', $this->issues->resolve($request->user(), $q)->key);
            } catch (ValidationException) {
                // Not found: fall through to the result list (which will be empty).
            }
        }

        return Inertia::render('Search', [
            'peek' => $this->peek($request),
            'issues' => IssueResource::collection($this->issues->list($request->user(), null, $params))->response()->getData(true),
            'filter' => (object) $this->filters->normalize($params, $request->user()),
            'sort' => $params['sort'] ?? null,
            'filter_options' => $this->filters->options($request->user()),
            ...$this->saved->forPage($request->user()),
            // Bulk edit is offered when at least one project in reach takes writes from this person.
            // From my_role, one query: Owners and Admins who haven't joined a project can't write there (ProjectPolicy joinFirst).
            'can' => ['bulk' => $request->user()->canWrite() && $request->user()->accessibleProjects()->get()->contains(fn ($p) => ProjectRole::tryFrom((string) $p->my_role)?->canWrite())],
            // B-R10: the selection can start runs when a provider and Mode C are on; each project's own switch is checked at start.
            'ask' => $this->canAsk() ? $this->askAgent($request->user(), $this->current->id()) : null,
        ]);
    }

    private function canAsk(): bool
    {
        $workspace = $this->current->get();

        return (bool) $workspace->setting('mode_c_enabled') && app(AiSettingsService::class)->for($workspace) !== null;
    }

    public function dashboard(BoardFilterRequest $request): Response
    {
        $user = $request->user();
        $filters = Arr::only($request->validated(), ['category', 'resolution']);
        $projects = $user->accessibleProjects()->active()->orderBy('key')->limit(50)->get();
        $summaries = $this->dashboard->summaries($projects);

        return Inertia::render('Dashboard', [
            'myIssues' => IssueResource::collection($this->dashboard->myIssues($user, 50, $filters))->resolve(),
            'watching' => IssueResource::collection($this->dashboard->watching($user))->resolve(),
            'group' => $user->my_issues_group ?? 'focus',
            'assignedOpen' => $this->dashboard->openAssignedCount($user),
            'filters' => (object) array_filter($filters),
            // A2: what this person can decide here (their agents' requests, and every request in projects they administer).
            'pendingApprovals' => ApprovalRequestResource::collection(app(ApprovalService::class)->decidableBy($user, app(CurrentWorkspace::class)->get()))->resolve(),
            'projects' => $projects->map(fn ($p) => [
                'key' => $p->key,
                'name' => $p->name,
                'my_role' => $p->my_role,
                'summary' => $summaries[$p->id],
            ])->all(),
        ]);
    }
}
