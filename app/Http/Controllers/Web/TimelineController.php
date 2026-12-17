<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\PresentsIssue;
use App\Http\Requests\Timeline\TimelineRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Services\TimelineService;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Spec 7.13, 10-R12: the timeline page, thin over TimelineService. Drags go to the ordinary issue update route. */
class TimelineController extends Controller
{
    use PresentsIssue;

    public function show(TimelineRequest $request, Project $project, TimelineService $timeline): Response
    {
        Gate::authorize('view', $project);

        return Inertia::render('Projects/Timeline', [
            'peek' => $this->peek($request),
            'project' => (new ProjectResource($project))->resolve(),
            'timeline' => $timeline->timeline($project, $request->user(), $request->validated()),
            'expand' => $request->validated('expand', []),
            // Bars of this project move when the viewer may contribute; the update route checks each issue again.
            'can' => ['edit' => $request->user()->can('contribute', $project)],
        ]);
    }
}
