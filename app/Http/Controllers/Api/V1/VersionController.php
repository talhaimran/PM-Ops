<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\VersionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Versions\ReleaseVersionRequest;
use App\Http\Requests\Versions\StoreVersionRequest;
use App\Http\Requests\Versions\UpdateVersionRequest;
use App\Http\Resources\VersionResource;
use App\Models\Version;
use App\Services\Pagination;
use App\Services\ProjectService;
use App\Services\ReleaseNotesService;
use App\Services\VersionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class VersionController extends Controller
{
    public function __construct(private ProjectService $projects, private VersionService $versions) {}

    /** List a project's versions, unreleased first. Archived ones only with `status=archived`; `status` may also be unreleased or released. */
    public function index(Request $request, string $key): AnonymousResourceCollection
    {
        $project = $this->projects->resolve($request->user(), $key);
        $data = $request->validate(['status' => ['nullable', Rule::enum(VersionStatus::class)], 'cursor' => ['nullable', 'string', 'max:100']]);
        $query = $this->versions->list($project, $data['status'] ?? null);
        [$perPage, $page] = Pagination::resolve($data['cursor'] ?? null, $request->integer('per_page'), $request->integer('page'));

        return Pagination::collection(VersionResource::class, $query->paginate($perPage, page: $page));
    }

    /** Create an unreleased version. The name is unique in the project, case aside, and has no comma. */
    public function store(StoreVersionRequest $request, string $key): JsonResponse
    {
        $project = $this->projects->resolve($request->user(), $key);
        Gate::authorize('contribute', $project);

        return $this->present($this->versions->create($project, $request->user(), $request->validated()))->response()->setStatusCode(201);
    }

    /**
     * Get a version by name or id, with its issue counts (total, open, resolved) and, in `meta.summary`, the release
     * summary over the issues you can see: counts per status category, open and resolved, points, and warnings.
     */
    public function show(Request $request, string $key, string $versionRef): VersionResource
    {
        $project = $this->projects->resolve($request->user(), $key);
        $version = $this->versions->resolve($project, $versionRef);

        return $this->present($version)->additional(['meta' => ['summary' => $this->versions->summary($version, $request->user())]]);
    }

    /** Edit name, description or dates; archive or restore with `status`, or set `unreleased` to undo a release. `released` is set only by the Release action. */
    public function update(UpdateVersionRequest $request, string $key, string $versionRef): VersionResource
    {
        $project = $this->projects->resolve($request->user(), $key);
        Gate::authorize('contribute', $project);

        return $this->present($this->versions->update($this->versions->resolve($project, $versionRef), $request->user(), $request->validated()));
    }

    /**
     * Release an unreleased version. Without `confirm: true` it is a preview that changes nothing (`meta.released` false,
     * `meta.preview`: the summary plus `suggested_target` and `targets`). With it, open issues move to
     * `move_open_issues_to` (another unreleased version, or `none` to leave them), then the version is released on
     * `release_date` (default today). `meta.warnings` lists open, blocked and open-PR counts either way.
     */
    public function release(ReleaseVersionRequest $request, string $key, string $versionRef): VersionResource
    {
        $project = $this->projects->resolve($request->user(), $key);
        Gate::authorize('contribute', $project);
        $result = $this->versions->release($this->versions->resolve($project, $versionRef), $request->user(), $request->validated());

        return $this->present($result['version'])->additional(['meta' => Arr::except($result, 'version')]);
    }

    /**
     * The version's resolution Done issues you can see (at most 200, newest resolved first), grouped as release notes
     * are: `features` (stories, epics, initiatives), `fixes` (bugs), `improvements` (the rest), each {key, title, type, resolved_at}.
     * `meta.truncated` is true when there were more than 200 and the oldest resolved were left out.
     * Write the notes yourself; a person publishes them in PmOps.
     */
    public function notesSources(Request $request, string $key, string $versionRef, ReleaseNotesService $notes): JsonResponse
    {
        $project = $this->projects->resolve($request->user(), $key);

        $sources = $notes->sources($this->versions->resolve($project, $versionRef), $request->user());

        return response()->json(['data' => Arr::except($sources, 'truncated'), 'meta' => ['truncated' => $sources['truncated']]]);
    }

    private function present(Version $version): VersionResource
    {
        return new VersionResource($this->versions->withCounts(Version::query())->findOrFail($version->id));
    }
}
