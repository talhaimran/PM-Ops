<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\AssignCategoryRequest;
use App\Http\Requests\Projects\CategoryRequest;
use App\Http\Requests\Projects\MoveCategoryRequest;
use App\Models\Project;
use App\Models\ProjectCategory;
use App\Services\CurrentWorkspace;
use App\Services\ProjectCategoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Projects (spec 7.15, 5-R6): Owners and Admins, web only. */
class ProjectCategoryController extends Controller
{
    public function __construct(private CurrentWorkspace $current, private ProjectCategoryService $categories) {}

    public function index(): Response
    {
        $workspace = $this->current->get();
        Gate::authorize('manageCategories', $workspace);

        return Inertia::render('Settings/Projects', [
            'categories' => ProjectCategory::where('workspace_id', $workspace->id)->withCount('projects')->orderBy('position')->orderBy('id')->get()
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'projects' => $c->projects_count])->all(),
            // Active projects: an archived one is read-only, so it can't be re-categorized.
            'projects' => $workspace->projects()->active()->orderBy('key')->get(['id', 'key', 'name', 'category_id'])
                ->map(fn ($p) => ['key' => $p->key, 'name' => $p->name, 'category_id' => $p->category_id])->all(),
        ]);
    }

    public function store(CategoryRequest $request): RedirectResponse
    {
        // CategoryRequest authorized manageCategories before validating.
        $this->categories->create($request->validated('name'), $request->user());

        return back();
    }

    public function update(CategoryRequest $request, ProjectCategory $category): RedirectResponse
    {
        // CategoryRequest authorized manageCategories before validating.
        $this->categories->rename($category, $request->validated('name'), $request->user());

        return back();
    }

    public function move(MoveCategoryRequest $request, ProjectCategory $category): RedirectResponse
    {
        Gate::authorize('manageCategories', $this->current->get());
        $this->categories->move($category, $request->validated('direction'), $request->user());

        return back();
    }

    public function destroy(Request $request, ProjectCategory $category): RedirectResponse
    {
        Gate::authorize('manageCategories', $this->current->get());
        $this->categories->delete($category, $request->user());

        return back();
    }

    public function assign(AssignCategoryRequest $request, Project $project): RedirectResponse
    {
        // AssignCategoryRequest authorized manageCategories before validating.
        $id = $request->validated('category_id');
        $this->categories->assign($project, $id ? ProjectCategory::findOrFail($id) : null, $request->user());

        return back();
    }
}
