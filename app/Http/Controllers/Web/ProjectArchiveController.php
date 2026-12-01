<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\ProjectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Spec 7.15 (5-R1): archive and restore, web only, for whoever may delete the project. */
class ProjectArchiveController extends Controller
{
    public function __construct(private ProjectService $projects) {}

    public function archive(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('archive', $project);
        $this->projects->archive($project, $request->user());

        return redirect()->route('projects.index');
    }

    public function restore(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('archive', $project);
        $this->projects->restore($project, $request->user());

        return back();
    }
}
