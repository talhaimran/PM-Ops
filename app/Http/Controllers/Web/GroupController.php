<?php

namespace App\Http\Controllers\Web;

use App\Enums\ProjectRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Groups\AddGroupMembersRequest;
use App\Http\Requests\Groups\AttachGroupRequest;
use App\Http\Requests\Groups\GroupRequest;
use App\Http\Requests\Projects\UpdateMemberRoleRequest;
use App\Models\Group;
use App\Models\Project;
use App\Services\CurrentWorkspace;
use App\Services\GroupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Groups (Owners and Admins) and a project's groups (its Admins), spec 7.15 / 5-R9. Web only, people only:
 * agents never get settings (spec 5), and ProjectPolicy::manage refuses tokens.
 */
class GroupController extends Controller
{
    public function __construct(private CurrentWorkspace $current, private GroupService $groups) {}

    public function index(): Response
    {
        $workspace = $this->current->get();
        Gate::authorize('manageGroups', $workspace);

        $deactivated = $workspace->allMembers()->wherePivotNotNull('deactivated_at')->pluck('users.id')->flip();

        return Inertia::render('Settings/Groups', [
            // shortcut: every group with all its people and projects, uncapped; paginate if workspaces reach hundreds of groups.
            'groups' => Group::where('workspace_id', $workspace->id)
                ->with(['members' => fn ($q) => $q->orderBy('name'), 'projects' => fn ($q) => $q->orderBy('key')])->orderBy('name')->get()
                ->map(fn (Group $g) => [
                    'id' => $g->id, 'name' => $g->name, 'handle' => $g->handle,
                    'members' => $g->members->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'deactivated' => $deactivated->has($u->id)])->all(),
                    'projects' => $g->projects->map(fn ($p) => ['key' => $p->key, 'role' => $p->pivot->role])->all(),
                ])->all(),
        ]);
    }

    public function store(GroupRequest $request): RedirectResponse
    {
        // GroupRequest authorized manageGroups before validating.
        $this->groups->create($this->current->get(), $request->user(), $request->validated());

        return back();
    }

    public function update(GroupRequest $request, Group $group): RedirectResponse
    {
        $this->groups->update($group, $request->user(), $request->validated());

        return back();
    }

    public function destroy(Request $request, Group $group): RedirectResponse
    {
        Gate::authorize('manageGroups', $this->current->get());
        $this->groups->delete($group, $request->user());

        return back();
    }

    public function addMembers(AddGroupMembersRequest $request, Group $group): RedirectResponse
    {
        Gate::authorize('manageGroups', $this->current->get());
        $this->groups->addMembers($group, $request->user(), $request->validated('emails'));

        return back();
    }

    public function removeMember(Request $request, Group $group, int $user): RedirectResponse
    {
        Gate::authorize('manageGroups', $this->current->get());
        $this->groups->removeMember($group, $request->user(), $this->groups->member($group, $user));

        return back();
    }

    public function attach(AttachGroupRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('manage', $project);
        $group = $this->groups->resolve($this->current->get(), $request->validated('group'));
        $this->groups->attach($project, $group, ProjectRole::from($request->validated('role')), $request->user());

        return back();
    }

    public function changeRole(UpdateMemberRoleRequest $request, Project $project, Group $group): RedirectResponse
    {
        Gate::authorize('manage', $project);
        $this->groups->changeRole($project, $group, ProjectRole::from($request->validated('role')), $request->user());

        return back();
    }

    public function detach(Request $request, Project $project, Group $group): RedirectResponse
    {
        Gate::authorize('manage', $project);
        $this->groups->detach($project, $group, $request->user());

        return back();
    }
}
