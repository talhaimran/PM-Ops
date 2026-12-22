<?php

namespace App\Http\Controllers\Web;

use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspaces\DestroyWorkspaceRequest;
use App\Http\Requests\Workspaces\InviteToWorkspaceRequest;
use App\Http\Requests\Workspaces\ReassignIssuesRequest;
use App\Http\Requests\Workspaces\RemoveWorkspaceMemberRequest;
use App\Http\Requests\Workspaces\UpdateWorkspaceMemberRequest;
use App\Http\Requests\Workspaces\UpdateWorkspaceRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Policies\ProjectPolicy;
use App\Services\CurrentWorkspace;
use App\Services\InvitationService;
use App\Services\SocialSignInService;
use App\Services\WorkspaceMemberService;
use App\Services\WorkspaceService;
use App\Services\WorkspaceUsage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** /{workspace}/settings/general and /members (spec 7.0b). Web only: tokens never reach settings. */
class WorkspaceSettingsController extends Controller
{
    public function __construct(
        private CurrentWorkspace $current,
        private WorkspaceService $workspaces,
        private WorkspaceMemberService $members,
        private InvitationService $invitations,
    ) {}

    public function general(Request $request): Response
    {
        $workspace = $this->current->get();
        Gate::authorize('update', $workspace);

        return Inertia::render('Workspaces/Settings/General', [
            'settings' => [
                'name' => $workspace->name,
                'slug' => $workspace->slug,
                'members_can_create_projects' => (bool) $workspace->setting('members_can_create_projects'),
            ],
            'deletionScheduledAt' => $workspace->deletion_scheduled_at,
            'can' => ['delete' => $request->user()->can('delete', $workspace)],
        ]);
    }

    public function update(UpdateWorkspaceRequest $request): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('update', $workspace);
        $data = $request->validated();

        $this->workspaces->rename($workspace, $data['name'], $data['slug']);
        $this->workspaces->updateSettings($workspace, ['members_can_create_projects' => (bool) $data['members_can_create_projects']]);

        return redirect(route('settings.general', ['workspace' => $workspace->slug], false));
    }

    public function destroy(DestroyWorkspaceRequest $request): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('delete', $workspace);
        $this->workspaces->scheduleDeletion($workspace, $request->user(), $request->validated('confirm_slug'));

        return redirect(route('dashboard', ['workspace' => $workspace->slug], false));
    }

    public function security(): Response
    {
        $workspace = $this->current->get();
        Gate::authorize('manageSecurity', $workspace);

        return Inertia::render('Workspaces/Settings/Security', [
            'require2fa' => (bool) $workspace->setting('require_2fa'),
            'agentsEnabled' => (bool) $workspace->setting('agents_enabled'),
            'members' => $workspace->members()->count(),
            'membersWithout2fa' => $workspace->members()->whereNull('two_factor_confirmed_at')->count(),
            'signInMethods' => array_values($workspace->setting('sign_in_methods')),
            'configured' => app(SocialSignInService::class)->configured(),
        ]);
    }

    public function updateSecurity(Request $request): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageSecurity', $workspace);
        $on = $request->validate(['require_2fa' => ['required', 'boolean']])['require_2fa'];
        // Whoever turns it on would otherwise be sent to setup on their next page.
        if ($on && ! $request->user()->hasEnabledTwoFactorAuthentication()) {
            throw ValidationException::withMessages(['require_2fa' => 'Turn on two-factor authentication for your own account first, or you would be locked out.']);
        }
        $this->workspaces->updateSettings($workspace, ['require_2fa' => (bool) $on]);

        return back();
    }

    /** Spec 8 (A-L11): a workspace-wide switch; off, every agent call is refused with agents_disabled. */
    public function updateAgentPolicy(Request $request): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageSecurity', $workspace);
        $on = $request->validate(['agents_enabled' => ['required', 'boolean']])['agents_enabled'];
        $this->workspaces->updateSettings($workspace, ['agents_enabled' => (bool) $on], 'agent_policy.changed');

        return back();
    }

    /** Spec 7.0f: which sign-in methods may enter; at least one, and never the one this session used. */
    public function updateSignInMethods(Request $request): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageSecurity', $workspace);
        $all = ['password', ...array_keys(SocialSignInService::PROVIDERS)];
        $methods = $request->validate([
            'sign_in_methods' => ['required', 'array', 'min:1'],
            'sign_in_methods.*' => ['string', Rule::in($all)],
        ], ['sign_in_methods.required' => 'Keep at least one way to sign in.', 'sign_in_methods.min' => 'Keep at least one way to sign in.'])['sign_in_methods'];
        $mine = $request->session()->get('auth.method', 'password');
        if (! in_array($mine, $methods, true)) {
            $how = $mine === 'password' ? 'a password' : SocialSignInService::PROVIDERS[$mine];
            throw ValidationException::withMessages(['sign_in_methods' => "You signed in with {$how}. Keep it on, or sign in another way first."]);
        }
        $this->workspaces->updateSettings($workspace, ['sign_in_methods' => array_values(array_intersect($all, $methods))]);

        return back();
    }

    public function members(Request $request, WorkspaceUsage $usage): Response
    {
        $workspace = $this->current->get();
        Gate::authorize('manageMembers', $workspace);

        // 5-D1: deactivated people stay listed, with the roles Reactivate gives back.
        $members = $workspace->allMembers()
            ->with(['projects' => fn ($q) => $q->where('projects.workspace_id', $workspace->id)->orderBy('key')])
            ->orderBy('name')->get();
        $billed = $usage->people($workspace, withInvitations: false);
        $open = $this->members->openIssueCounts($workspace, $members->filter(fn (User $m) => $m->pivot->deactivated_at), $request->user());
        $projects = $workspace->projects()->orderBy('key')
            ->with(['activeMembers' => fn ($q) => $q->where('project_user.role', ProjectRole::Admin->value)])->get();

        return Inertia::render('Workspaces/Settings/Members', [
            'members' => $members->map(fn (User $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'email' => $m->email,
                'role' => $m->pivot->role,
                'billed' => $billed[strtolower($m->email)] ?? false,
                'deactivated' => $m->pivot->deactivated_at !== null,
                // 5-R16: what the reassign dialog offers to move.
                'open_issues' => $open[$m->id] ?? null,
                'projects' => $m->projects->map(fn ($p) => ['key' => $p->key, 'role' => $p->pivot->role])->all(),
                'last_active_at' => $m->pivot->last_active_at,
                'two_factor' => $m->two_factor_confirmed_at !== null,
            ])->all(),
            'invitations' => $workspace->invitations()->with('project', 'inviter')->orderBy('email')->get()
                ->map(fn (WorkspaceInvitation $i) => [
                    'id' => $i->id,
                    'email' => $i->email,
                    'role' => $i->role->value,
                    'project' => $i->project?->key,
                    'project_role' => $i->project_role?->value,
                    'invited_by' => $i->inviter?->name,
                    'expires_at' => $i->expires_at,
                ])->all(),
            // 5-R3: archived projects are left out of the picker; soleAdminOf still covers them.
            'projects' => $projects->filter->isWritable()->pluck('key')->values()->all(),
            // Who needs a new project admin picked before they can be removed.
            'soleAdminOf' => (object) $projects->filter(fn ($p) => $p->activeMembers->count() === 1)
                ->groupBy(fn ($p) => $p->activeMembers->first()->id)->map(fn ($ps) => $ps->pluck('key')->values()->all())->all(),
            'can' => ['manageOwners' => $request->user()->can('manageOwners', $workspace)],
        ]);
    }

    public function invite(InviteToWorkspaceRequest $request): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageMembers', $workspace);
        $data = $request->validated();

        $project = null;
        if (filled($data['project'] ?? null)) {
            $project = $workspace->projects()->where('key', strtoupper($data['project']))->first()
                ?? throw ValidationException::withMessages(['project' => "No project {$data['project']} in {$workspace->name}. Projects: ".$workspace->projects()->active()->orderBy('key')->pluck('key')->implode(', ').'.']);
            // 5-R2: an invitation would add a member to it.
            $project->isWritable() || throw ValidationException::withMessages(['project' => ProjectPolicy::archived($project)]);
        }
        $this->invitations->invite(
            $workspace, $request->user(), $data['email'], WorkspaceRole::from($data['role']),
            $project, $project ? ProjectRole::from($data['project_role'] ?? ProjectRole::Member->value) : null,
        );

        return back();
    }

    public function resend(int $invitation): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageMembers', $workspace);
        $this->invitations->resend($workspace->invitations()->findOrFail($invitation));

        return back();
    }

    public function revoke(Request $request, int $invitation): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageMembers', $workspace);
        $this->invitations->revoke($workspace->invitations()->findOrFail($invitation), $request->user());

        return back();
    }

    public function updateMember(UpdateWorkspaceMemberRequest $request, int $user): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageMembers', $workspace);
        $this->members->changeRole($workspace, $request->user(), $this->member($workspace, $user), WorkspaceRole::from($request->validated('role')));

        return back();
    }

    public function removeMember(RemoveWorkspaceMemberRequest $request, int $user): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageMembers', $workspace);
        // A deactivated person can be removed too (no seat needed).
        $this->members->remove($workspace, $request->user(), $this->member($workspace, $user, deactivated: null), array_change_key_case($request->validated('new_admins') ?? [], CASE_UPPER));

        return back();
    }

    /** 5-D1, 5-R14: deactivates; a sole project Admin needs new_admins like removeMember. */
    public function deactivateMember(RemoveWorkspaceMemberRequest $request, int $user): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageMembers', $workspace);
        $this->members->deactivate($workspace, $request->user(), $this->member($workspace, $user), array_change_key_case($request->validated('new_admins') ?? [], CASE_UPPER));

        return back();
    }

    public function reactivateMember(Request $request, int $user): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageMembers', $workspace);
        $this->members->reactivate($workspace, $request->user(), $this->member($workspace, $user, deactivated: true));

        return back();
    }

    /** 5-R16: the reassign dialog's preview, flashed like the bulk edit bar's. */
    public function previewReassign(ReassignIssuesRequest $request, int $user): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageMembers', $workspace);

        return back()->with('bulk', ['preview' => $this->members->previewReassign($workspace, $request->user(), $this->member($workspace, $user, deactivated: true), $request->validated('to'))]);
    }

    public function reassign(ReassignIssuesRequest $request, int $user): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageMembers', $workspace);
        $result = $this->members->reassign($workspace, $request->user(), $this->member($workspace, $user, deactivated: true), $request->validated('to'), $request->validated('items'));
        $count = count($result['applied']);
        $back = back()->with('bulk', ['result' => ['applied' => $result['applied'], 'skipped' => $result['skipped'], 'unchanged' => $result['unchanged']]]);
        if ($result['refused']) {
            $back->with('warning', $result['refused']);
        }

        // One Undo for the batch (BulkEditService::undo), as the bulk edit bar's.
        return $result['undo'] ? $back->with('undo', [
            'message' => 'Reassigned '.($count === 1 ? '1 issue' : "{$count} issues"),
            'method' => 'post',
            'url' => route('bulk-edit.undo'),
            'data' => ['token' => $result['undo']],
        ]) : $back;
    }

    /** $deactivated: false an active member, true a deactivated one, null either. */
    private function member(Workspace $workspace, int $id, ?bool $deactivated = false): User
    {
        $members = match ($deactivated) {
            false => $workspace->members(),
            true => $workspace->allMembers()->wherePivotNotNull('deactivated_at'),
            null => $workspace->allMembers(),
        };

        return $members->findOrFail($id);
    }
}
