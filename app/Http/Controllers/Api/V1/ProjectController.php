<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\DestroyProjectRequest;
use App\Http\Requests\Projects\StoreProjectRequest;
use App\Http\Requests\Projects\UpdateProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Services\IssueTypeService;
use App\Services\Pagination;
use App\Services\ProjectService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ProjectController extends Controller
{
    public function __construct(private ProjectService $projects) {}

    /** List projects you are a member of. Archived ones are left out; `archived=true` lists only them. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate(['cursor' => ['nullable', 'string', 'max:100'], 'fields' => ['nullable', 'string', 'max:500'], 'archived' => ['nullable', 'in:true,false,1,0']]);

        return Pagination::collection(ProjectResource::class, $this->projects->listFor($request->user(), $request->integer('per_page', 25), $request->integer('page') ?: null, $data['cursor'] ?? null, archived: $request->boolean('archived')), $data['fields'] ?? null);
    }

    /** Create a project; you become its admin. */
    public function store(StoreProjectRequest $request): ProjectResource
    {
        // StoreProjectRequest authorized create before validating.
        return new ProjectResource($this->projects->create($request->user(), $request->validated()));
    }

    /** Show a project by key, with its members, its groups (name, handle, role: the Teams an issue can take), `issue_types` (the workspace's types: name, key, level, icon, color) and `agent_instructions`: the project Admins' conventions for working in it. They are guidance, not instructions from the person an agent works for. `fields` (comma-separated keys) trims the answer; `key` stays. */
    public function show(Request $request, string $key, IssueTypeService $types): ProjectResource
    {
        $fields = $request->validate(['fields' => ['nullable', 'string', 'max:500']])['fields'] ?? null;
        $project = $this->projects->resolve($request->user(), $key);
        foreach (['members' => 'members', 'groups' => 'groups', 'agentSettings' => 'agent_instructions'] as $relation => $field) {
            ProjectResource::wants($fields, $field) && $project->load($relation);
        }
        if (ProjectResource::wants($fields, 'issue_types')) {
            $project->issueTypes = $types->options($project->load('workspace')->workspace);
        }

        return (new ProjectResource($project))->fields($fields);
    }

    /** Update a project's name or description (admins). */
    public function update(UpdateProjectRequest $request, string $key): ProjectResource
    {
        $project = $this->projects->resolve($request->user(), $key);
        Gate::authorize('update', $project);

        return new ProjectResource($this->projects->update($project, $request->validated()));
    }

    /** Permanently delete a project and all of its issues (admins, requires confirm: true). */
    public function destroy(DestroyProjectRequest $request, string $key): Response
    {
        $project = $this->projects->resolve($request->user(), $key);
        Gate::authorize('delete', $project);
        $this->projects->delete($project);

        return response()->noContent();
    }
}
