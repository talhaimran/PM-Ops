<?php

namespace App\Http\Controllers\Web;

use App\Enums\VersionStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\PresentsIssue;
use App\Http\Requests\Versions\ReleaseVersionRequest;
use App\Http\Requests\Versions\StoreVersionRequest;
use App\Http\Requests\Versions\UpdateVersionRequest;
use App\Http\Resources\IssueResource;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\VersionResource;
use App\Models\Project;
use App\Models\Version;
use App\Services\IssueService;
use App\Services\VersionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Spec 7.7 on the web: thin over VersionService, the same Form Requests as the API. Anyone who may contribute writes (8-R2). */
class VersionController extends Controller
{
    use PresentsIssue;

    public function __construct(private VersionService $versions, private IssueService $issues) {}

    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);
        // Every status in one query: unreleased, released, then archived.
        $all = $this->versions->withCounts($project->versions()->getQuery())
            ->orderByRaw('field(status, ?, ?, ?)', [VersionStatus::Unreleased->value, VersionStatus::Released->value, VersionStatus::Archived->value])->orderBy('name')->get();

        return Inertia::render('Projects/Versions', [
            'project' => (new ProjectResource($project))->resolve(),
            'versions' => VersionResource::collection($all)->resolve(),
            'can' => ['contribute' => $request->user()->can('contribute', $project)],
        ]);
    }

    public function store(StoreVersionRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('contribute', $project);
        $this->versions->create($project, $request->user(), $request->validated());

        return back();
    }

    public function show(Request $request, Project $project, Version $version): Response
    {
        Gate::authorize('view', $project);
        $user = $request->user();
        $version->setRelation('project', $project);
        // An unreleased version also carries what the release dialog offers (8-R9); the preview changes nothing.
        $summary = $version->status === VersionStatus::Unreleased
            ? $this->versions->release($version, $user, [])['preview']
            : $this->versions->summary($version, $user);
        // Queried by id, not through the filter: a version named "none" would read as the filter's keyword.
        $issues = $this->issues->query($user, $project, [])->whereHas('fixVersions', fn ($v) => $v->whereKey($version->id))
            ->withBlocked($user)->withPr()->with(IssueService::DISPLAY)->paginate(50);

        return Inertia::render('Projects/Release', [
            'peek' => $this->peek($request),
            'project' => (new ProjectResource($project))->resolve(),
            'version' => (new VersionResource($this->versions->withCounts(Version::query())->findOrFail($version->id)))->resolve(),
            'summary' => $summary,
            'issues' => IssueResource::collection($issues)->response()->getData(true),
            'can' => ['contribute' => $user->can('contribute', $project)],
        ]);
    }

    public function update(UpdateVersionRequest $request, Project $project, Version $version): RedirectResponse
    {
        Gate::authorize('contribute', $project);
        $this->versions->update($version->setRelation('project', $project), $request->user(), $request->validated());

        return back();
    }

    public function release(ReleaseVersionRequest $request, Project $project, Version $version): RedirectResponse
    {
        Gate::authorize('contribute', $project);
        $result = $this->versions->release($version->setRelation('project', $project), $request->user(), $request->validated());

        if (! $result['released']) {
            return back();
        }
        $message = "{$version->name} released.";
        if ($result['moved'] > 0) {
            $noun = $result['moved'] === 1 ? 'issue' : 'issues';
            $message .= " {$result['moved']} open {$noun} moved to {$result['target']}.";
        }

        return back()->with('warning', $message);
    }
}
