<?php

namespace App\Http\Controllers\Web;

use App\Enums\ProjectRole;
use App\Enums\SprintState;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\DestroyProjectRequest;
use App\Http\Requests\Projects\StoreWebProjectRequest;
use App\Http\Requests\Projects\UpdatePlanningRequest;
use App\Http\Requests\Projects\UpdateProjectRequest;
use App\Http\Resources\ColumnResource;
use App\Http\Resources\LabelResource;
use App\Http\Resources\ProjectInvitationResource;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\StatusResource;
use App\Models\Column;
use App\Models\Group;
use App\Models\Issue;
use App\Models\Project;
use App\Models\WorkspaceInvitation;
use App\Services\AiSettingsService;
use App\Services\CurrentWorkspace;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\WorkspaceMemberService;
use App\Support\ProjectTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function __construct(private ProjectService $projects) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Projects/Index', [
            'projects' => ProjectResource::collection($user->accessibleProjects()->active()->orderBy('key')->get())->resolve(),
            // 5-R3: the Archived tab. Read-only, with Restore for whoever may.
            'archived' => ProjectResource::collection($user->accessibleProjects()->whereNotNull('projects.archived_at')->orderBy('key')->get())->resolve(),
            // 5-R8: the "Copy setup from" choices; the server still takes an archived key.
            'copyable' => $user->accessibleProjects()->active()->orderBy('key')->get(['projects.key', 'projects.name'])->map->only(['key', 'name'])->all(),
            // The first card is today's default setup (id '' = no template).
            'templates' => collect(['' => ['name' => 'Default', 'columns' => Column::DEFAULTS], ...ProjectTemplates::all()])->map(fn ($t, $id) => ['id' => (string) $id, 'name' => $t['name'], 'columns' => array_keys($t['columns'])])->values()->all(),
            'invitations' => ProjectInvitationResource::collection(
                // Only to a verified address: anyone can type an email they don't own.
                $user->hasVerifiedEmail() ? WorkspaceInvitation::with('project')->where('email', strtolower($user->email))->latest()->get() : []
            )->resolve(),
            'can' => [
                'create' => $user->can('create', Project::class),
                // Owners and Admins see every project; ones they aren't in show "Join as Admin" (spec 7.0b).
                'join' => $user->can('viewAllProjects', app(CurrentWorkspace::class)->get()),
            ],
        ]);
    }

    public function join(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('join', $project);
        app(WorkspaceMemberService::class)->joinProjectAsAdmin($project, $request->user());

        return redirect()->route('projects.show', $project->key);
    }

    public function store(StoreWebProjectRequest $request): RedirectResponse
    {
        // StoreProjectRequest authorized create before validating.
        $project = $this->projects->create($request->user(), $request->validated());

        return redirect()->route('projects.settings', $project->key);
    }

    /** The members the composer's @ list offers: the project's, only to someone who can see the project. */
    public function mentionable(Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        return response()->json(['members' => $project->activeMembers()->orderBy('name')->get(['users.name', 'users.email'])->map(fn ($u) => ['name' => $u->name, 'email' => $u->email])->all()]);
    }

    public function settings(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);
        $project->load(['members' => fn ($q) => $q->orderBy('name'), 'invitations', 'agentSettings']);
        $canManage = $request->user()->can('manage', $project);
        $workspace = app(CurrentWorkspace::class)->get();

        return Inertia::render('Projects/Settings', [
            'project' => (new ProjectResource($project))->resolve(),
            'invitations' => $canManage ? ProjectInvitationResource::collection($project->invitations)->resolve() : [],
            'roles' => ProjectRole::values(),
            // A5: Mode C runs only when all three are on; the page says which one is off.
            'modeC' => [
                'project' => (bool) ($project->agentSettings?->mode_c_enabled ?? true),
                'workspace' => (bool) $workspace->setting('mode_c_enabled'),
                'provider' => app(AiSettingsService::class)->for($workspace) !== null,
            ],
            // 10-R1, 10-R3: the switch dialog's count (open level 0 and -1 issues with no value in the other unit) and the active sprint, if any.
            'planning' => [
                'estimate_unit' => $project->estimate_unit,
                'sprints_enabled' => $project->sprints_enabled,
                'done_clear_days' => $project->done_clear_days,
                'unestimated' => Issue::visibleTo($request->user())->where('issues.project_id', $project->id)->onBoard()->open()
                    ->whereNull($project->estimate_unit === 'hours' ? 'story_points' : 'estimate_hours')->count(),
                'active_sprint' => $project->sprints()->where('state', SprintState::Active->value)->value('name'),
            ],
            'labels' => LabelResource::collection($project->labels()->get())->resolve(),
            // 5-R9: the groups on this project; the picker offers every group of the workspace to its Admins.
            // shortcut: groups, the picker and access load uncapped; cap or search them if a workspace reaches hundreds of groups.
            'groups' => Group::visibleIn($project)->withCount('members')->orderBy('name')->get()
                ->map(fn (Group $g) => ['id' => $g->id, 'name' => $g->name, 'handle' => $g->handle, 'role' => $g->role, 'members' => $g->members_count])->all(),
            'workspaceGroups' => $canManage ? Group::where('workspace_id', $project->workspace_id)->orderBy('name')->get(['id', 'name', 'handle'])->toArray() : [],
            // Per member: their direct role (null when only a group puts them here) and the groups that do.
            'access' => $this->access($project),
            // Each column's statuses carry their id (the column editor removes by id); the library is what can be added.
            'columns' => $project->columns()->with(['statuses', 'wipLimit'])->withCount('issues')->get()->map(fn ($c) => [
                ...(new ColumnResource($c))->resolve(),
                'statuses' => $c->statuses->map(fn ($s) => ['id' => $s->id, ...(new StatusResource($s))->resolve()])->all(),
            ])->all(),
            'library' => $canManage ? $workspace->statuses()->orderBy('name')->get()->map(fn ($s) => ['id' => $s->id, ...(new StatusResource($s))->resolve()])->all() : [],
            // Admin-only (spec 5.1): restore from here until issues:purge removes them after 30 days.
            'deletedIssues' => $canManage ? app(IssueService::class)->deleted($project) : [],
            'can' => ['manage' => $canManage, 'contribute' => $request->user()->can('contribute', $project), 'archive' => $request->user()->can('archive', $project), 'export' => $request->user()->can('export', $project)],
        ]);
    }

    /** @return array<int, array{direct: ?string, groups: list<string>}> member id => where their role comes from */
    private function access(Project $project): array
    {
        $direct = DB::table('project_user')->where('project_id', $project->id)->pluck('direct_role', 'user_id');
        $via = Group::visibleIn($project)->join('group_user', 'group_user.group_id', '=', 'groups.id')->orderBy('handle')
            ->select('group_user.user_id', 'groups.handle')->get()->groupBy('user_id');

        return $direct->map(fn ($role, $id) => ['direct' => $role, 'groups' => ($via[$id] ?? collect())->pluck('handle')->all()])->all();
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);
        $this->projects->update($project, $request->validated());

        return back();
    }

    public function updatePlanning(UpdatePlanningRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('manage', $project);
        $this->projects->updatePlanning($project, $request->user(), $request->validated());

        return back();
    }

    public function destroy(DestroyProjectRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('delete', $project);
        $this->projects->delete($project);

        return redirect()->route('projects.index');
    }
}
