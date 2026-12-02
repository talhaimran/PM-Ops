<?php

namespace App\Services;

use App\Enums\ProjectRole;
use App\Models\Group;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MembershipService
{
    public function __construct(private Entitlements $entitlements, private WorkspaceUsage $usage, private AuditLogger $audit, private GroupService $groups) {}

    /** Sets $member's direct role (5-D5): their role stays the highest of it and their groups' roles. */
    public function changeRole(Project $project, User $member, ProjectRole $role): void
    {
        // Spec 7.0c: a Viewer becoming Member or Admin needs a billed seat.
        $workspace = $project->workspace()->first();
        $this->lockedOn($project, $workspace, function () use ($workspace, $project, $member, $role) {
            $now = $this->usage->isBilled($workspace, $member->email);
            $this->entitlements->ensurePerson($workspace, $now, $now === true || $role !== ProjectRole::Viewer);
            $from = $project->members()->whereKey($member->id)->first()?->pivot->role;
            $billedBefore = $this->usage->memberBilled($workspace, $member->email) === true;
            $changes = $this->setDirect($project, $member, $role, 'role');
            $to = $changes ? $changes[0]['to'] : $from;
            // Platform management hears of it only when the change flips billing (3-R21).
            $this->audit->log('project.member_role_changed', $member, [
                'project' => $project->key, 'from' => $from, 'to' => $to, 'user_id' => $member->id, 'email' => $member->email,
                'billed_before' => $billedBefore, 'billed_after' => $this->usage->memberBilled($workspace, $member->email) === true,
            ], $workspace);
        });
    }

    /** Takes away $member's direct role; a role a group gives stays (5-D5), and someone with only that is refused. */
    public function remove(Project $project, User $member): void
    {
        $workspace = $project->workspace()->first();
        $this->lockedOn($project, $workspace, function () use ($workspace, $project, $member) {
            $row = DB::table('project_user')->where('project_id', $project->id)->where('user_id', $member->id)->first(['role', 'direct_role']);
            if ($row && $row->direct_role === null && ($via = $this->viaGroups($project, $member))) {
                throw ValidationException::withMessages([
                    'member' => "{$member->email} is in {$project->key} through {$via}. Take them out of the group, or take the group off {$project->key}.",
                ]);
            }
            $before = $this->billed($project, $member);
            $changes = $this->setDirect($project, $member, null, 'member');
            $to = $changes ? $changes[0]['to'] : $row?->role;
            if ($to === null) {
                $this->auditMember('project.member_removed', $project, $member, $row?->role, $before);
            } elseif ($to !== $row->role) {
                $this->audit->log('project.member_role_changed', $member, [
                    'project' => $project->key, 'from' => $row->role, 'to' => $to, 'user_id' => $member->id, 'email' => $member->email,
                    'billed_before' => $before, 'billed_after' => $this->billed($project, $member),
                ], $workspace);
            }
        });
    }

    /**
     * Puts $user in $project (or sets their direct role), and logs it with billed before/after: it can turn a Viewer into a
     * billed person (3-R21). Callers holding the workspace row lock the project row first (the project_user insert
     * share-locks it); ProjectService::create's project is new, so nobody else can hold it.
     */
    public function add(Project $project, User $user, ProjectRole $role): void
    {
        $before = $this->billed($project, $user);
        $project->members()->syncWithoutDetaching([$user->id => ['role' => $role->value, 'direct_role' => $role->value]]);
        $to = $this->groups->syncRoles($project, [$user->id])[0]['to'] ?? $role->value;
        $this->auditMember('project.member_added', $project, $user, $to, $before);
    }

    /** The project row, then the workspace row (CLAUDE.md lock order; group changes take them in this order too). */
    private function lockedOn(Project $project, Workspace $workspace, Closure $write): void
    {
        $this->entitlements->lockedAfter($workspace, fn () => Project::whereKey($project->id)->lockForUpdate()->first(), $write);
    }

    /** Writes the direct role (null: none) and recomputes the role, refusing if the project would lose its last Admin. */
    private function setDirect(Project $project, User $member, ?ProjectRole $role, string $field): array
    {
        return $this->groups->keepingAdmins([$project->id], $field, function () use ($project, $member, $role) {
            $project->members()->updateExistingPivot($member->id, ['direct_role' => $role?->value]);

            return $this->groups->syncRoles($project, [$member->id]);
        });
    }

    /** "@design, @qa": the groups that put $member in $project. */
    private function viaGroups(Project $project, User $member): string
    {
        return Group::visibleIn($project)->join('group_user', 'group_user.group_id', '=', 'groups.id')->where('group_user.user_id', $member->id)
            ->orderBy('handle')->pluck('handle')->map(fn ($h) => "@{$h}")->implode(', ');
    }

    private function billed(Project $project, User $user): bool
    {
        return $this->usage->memberBilled($project->workspace()->first(), $user->email) === true;
    }

    /** Only a billed flip is logged: a no-change add or remove is already in the project's own history. */
    private function auditMember(string $action, Project $project, User $user, ?string $role, bool $before): void
    {
        if ($before === $this->billed($project, $user)) {
            return;
        }
        $this->audit->log($action, $user, [
            'project' => $project->key, 'user_id' => $user->id, 'email' => $user->email, 'role' => $role,
            'billed_before' => $before, 'billed_after' => $this->billed($project, $user),
        ], $project->workspace()->first());
    }

    /** Keys of projects where $user is the only admin (they'd be left unmanageable without them), optionally in one workspace. */
    public function soleAdminProjectKeys(User $user, ?Workspace $workspace = null): array
    {
        return $user->projects()
            ->when($workspace, fn ($q) => $q->where('projects.workspace_id', $workspace->id))
            ->wherePivot('role', ProjectRole::Admin->value)
            // 5-D1: a deactivated Admin doesn't manage the project (nor is $user the only one while deactivated there).
            ->whereNotExists(Project::deactivatedRow())
            ->withCount(['activeMembers as admin_count' => fn ($q) => $q->where('project_user.role', ProjectRole::Admin->value)])
            ->orderBy('key')
            ->get()
            ->where('admin_count', 1)
            ->pluck('key')
            ->all();
    }

    /** Find a project member by email; 404 lists the members so callers can correct the input. */
    public function resolveMember(Project $project, string $email): User
    {
        $member = $project->members()->where('email', strtolower($email))->first();

        if ($member) {
            return $member;
        }

        $emails = $project->members()->orderBy('email')->limit(50)->pluck('email')->implode(', ');

        throw ValidationException::withMessages([
            'member' => "No member with email \"{$email}\" in {$project->key}. Members: {$emails}.",
        ])->status(404);
    }
}
