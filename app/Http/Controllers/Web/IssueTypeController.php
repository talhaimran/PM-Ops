<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\IssueTypes\SaveIssueTypeRequest;
use App\Services\CurrentWorkspace;
use App\Services\IssueTypeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Issue types (spec 7.6, 9-R5): Owners and Admins, web only; the rules are IssueTypeService's. */
class IssueTypeController extends Controller
{
    public function __construct(private CurrentWorkspace $current, private IssueTypeService $types) {}

    public function index(): Response
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $used = $this->types->usage($workspace);

        return Inertia::render('Workspaces/Settings/IssueTypes', [
            'types' => $workspace->issueTypes()->orderByDesc('level')->orderBy('id')->get()->map(fn ($t) => [
                'id' => $t->id, 'name' => $t->name, 'key' => $t->key, 'level' => $t->level, 'icon' => $t->icon, 'color' => $t->color, 'issues_count' => $used[$t->id] ?? 0,
            ])->values(),
            'icons' => IssueTypeService::ICONS,
            'colors' => IssueTypeService::COLORS,
        ]);
    }

    public function store(SaveIssueTypeRequest $request): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $this->types->create($workspace, $request->user(), $request->validated());

        return back();
    }

    public function update(SaveIssueTypeRequest $request, int $type): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $this->types->update($this->types->find($workspace, $type), $request->user(), $request->validated());

        return back();
    }

    public function destroy(int $type): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $this->types->delete($this->types->find($workspace, $type), auth()->user());

        return back();
    }
}
