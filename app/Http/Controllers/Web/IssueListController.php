<?php

namespace App\Http\Controllers\Web;

use App\Enums\ProjectRole;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\PresentsIssue;
use App\Http\Requests\Lists\IssueListRequest;
use App\Http\Resources\IssueResource;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Services\AiSettingsService;
use App\Services\CurrentWorkspace;
use App\Services\FieldValueService;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\SavedFilterService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class IssueListController extends Controller
{
    use PresentsIssue;

    public function __construct(private ProjectService $projects, private IssueService $issues, private CurrentWorkspace $current, private FilterService $filters, private SavedFilterService $saved, private FieldValueService $fieldValues) {}

    public function index(IssueListRequest $request, Project $project): Response
    {
        Gate::authorize('view', $project);
        $params = array_filter($request->validated(), fn ($v) => $v !== null && $v !== '');
        $fields = $this->fieldValues->columns($this->current->id(), $params['columns'] ?? null);

        return Inertia::render('Projects/Issues', [
            'peek' => $this->peek($request),
            'project' => (new ProjectResource($project))->resolve(),
            'issues' => $this->page($this->issues->list($request->user(), $project, $params), $fields),
            'filter' => (object) $this->filters->normalize($params, $request->user()),
            'sort' => $params['sort'] ?? null,
            'filter_options' => $this->filters->options($request->user(), $project),
            'sorts' => IssueService::SORTS,
            'columns' => $this->columns($fields),
            'options' => $this->projects->issueOptions($project),
            'can' => ['contribute' => $request->user()->can('contribute', $project)],
            ...$this->saved->forPage($request->user(), $project),
        ]);
    }

    public function search(IssueListRequest $request): Response|RedirectResponse
    {
        $go = $request->boolean('go');
        $params = array_filter(Arr::except($request->validated(), 'go'), fn ($v) => $v !== null && $v !== '');
        $fields = $this->fieldValues->columns($this->current->id(), $params['columns'] ?? null);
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
            'issues' => $this->page($this->issues->list($request->user(), null, $params), $fields),
            'filter' => (object) $this->filters->normalize($params, $request->user()),
            'sort' => $params['sort'] ?? null,
            'filter_options' => $this->filters->options($request->user()),
            'columns' => $this->columns($fields),
            ...$this->saved->forPage($request->user()),
            // Bulk edit is offered when at least one project in reach takes writes from this person.
            // From my_role, one query: Owners and Admins who haven't joined a project can't write there (ProjectPolicy joinFirst).
            'can' => ['bulk' => $request->user()->canWrite() && $request->user()->accessibleProjects()->get()->contains(fn ($p) => ProjectRole::tryFrom((string) $p->my_role)?->canWrite())],
            // B-R10: the selection can start runs when a provider and Mode C are on; each project's own switch is checked at start.
            'ask' => $this->canAsk() ? $this->askAgent($request->user(), $this->current->id()) : null,
        ]);
    }

    /** The page as JSON; only the chosen field columns' values are read (B2), not every value of every issue. */
    private function page(LengthAwarePaginator $issues, Collection $fields): array
    {
        $this->fieldValues->loadFor($issues->items(), $fields->pluck('id')->all());

        return IssueResource::collection($issues)->response()->getData(true);
    }

    /** 11-R15: the field columns chosen (`columns=key,key`); each row's values are in its `custom_fields`. */
    private function columns(Collection $fields): array
    {
        return $fields->map(fn ($f) => ['key' => $f->key, 'name' => $f->name, 'type' => $f->type->value])->all();
    }

    private function canAsk(): bool
    {
        $workspace = $this->current->get();

        return (bool) $workspace->setting('mode_c_enabled') && app(AiSettingsService::class)->for($workspace) !== null;
    }
}
