<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\VersionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Versions\StoreVersionRequest;
use App\Http\Requests\Versions\UpdateVersionRequest;
use App\Http\Resources\VersionResource;
use App\Models\Version;
use App\Services\Pagination;
use App\Services\ProjectService;
use App\Services\VersionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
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

    /** Get a version by name or id, with its issue counts (total, open, resolved). */
    public function show(Request $request, string $key, string $versionRef): VersionResource
    {
        $project = $this->projects->resolve($request->user(), $key);

        return $this->present($this->versions->resolve($project, $versionRef));
    }

    /** Edit name, description or dates; archive or restore with `status`, or set `unreleased` to undo a release. `released` is set only by the Release action. */
    public function update(UpdateVersionRequest $request, string $key, string $versionRef): VersionResource
    {
        $project = $this->projects->resolve($request->user(), $key);
        Gate::authorize('contribute', $project);

        return $this->present($this->versions->update($this->versions->resolve($project, $versionRef), $request->user(), $request->validated()));
    }

    private function present(Version $version): VersionResource
    {
        return new VersionResource($this->versions->withCounts(Version::query())->findOrFail($version->id));
    }
}
