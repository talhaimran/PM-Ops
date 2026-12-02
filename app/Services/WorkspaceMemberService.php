<?php

namespace App\Services;

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Enums\StatusCategory;
use App\Enums\WorkspaceRole;
use App\Models\Project;
use App\Models\SupportSession;
use App\Models\User;
use App\Models\Workspace;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Workspace roles and removal (spec 7.0b). Every change locks the workspace row and re-reads both roles, so two
 * Owners demoting or removing each other at the same moment can't leave the workspace without one.
 */
class WorkspaceMemberService
{
    public const LAST_OWNER = 'A workspace needs at least one Owner. Make someone else an Owner first.';

    public const OWNERS_ONLY = 'Only Owners can add, change or remove Owners.';

    public function __construct(
        private MembershipService $memberships, private AuditLogger $audit, private Entitlements $entitlements, private WorkspaceUsage $usage,
        private AgentService $agents, private GroupService $groups, private SupportSessionService $support, private IssueService $issues, private BulkEditService $bulk,
    ) {}

    public function changeRole(Workspace $workspace, User $actor, User $member, WorkspaceRole $role): void
    {
        // Spec 7.0c: a Member becoming Admin (or Owner) needs a billed seat.
        $this->entitlements->locked($workspace, function () use ($workspace, $actor, $member, $role) {
            $now = $this->usage->isBilled($workspace, $member->email);
            $this->entitlements->ensurePerson($workspace, $now, $now === true || $role !== WorkspaceRole::Member);
            $current = $this->lockAndCheck($workspace, $actor, $member, $role === WorkspaceRole::Owner, 'role');
            $billedBefore = $this->usage->memberBilled($workspace, $member->email) === true;
            if ($current === WorkspaceRole::Owner && $role !== WorkspaceRole::Owner) {
                $this->ensureAnotherOwner($workspace, $member, 'role');
            }
            $workspace->members()->updateExistingPivot($member->id, ['role' => $role->value]);

            if ($current !== $role) {
                $action = match (WorkspaceRole::Owner) {
                    $role => 'owner.added',
                    $current => 'owner.removed',
                    default => 'member.role_changed',
                };
                // billed_before/after: member.role_changed's system event says whether the change flipped billing (3-R21).
                $this->audit->log($action, $member, [
                    'from' => $current->value, 'to' => $role->value,
                    ...($action === 'member.role_changed' ? ['billed_before' => $billedBefore, 'billed_after' => $this->usage->memberBilled($workspace, $member->email) === true] : []),
                ], $workspace, $actor);
            }
        });
    }

    /**
     * Takes $member (active or deactivated) out of the workspace, every project and every group in it (5-R11), and revokes their agents there.
     * Anyone may leave; removing someone else needs an Owner or Admin. Removing someone deactivated needs no seat. $newAdmins (project key => email) names a new Admin for each project
     * $member is the only Admin of.
     *
     * @param  array<string, string>  $newAdmins
     */
    public function remove(Workspace $workspace, User $actor, User $member, array $newAdmins = []): void
    {
        $this->entitlements->lockedAfter($workspace, $this->projectsOf($workspace, $member), function () use ($workspace, $actor, $member, $newAdmins) {
            [$role, $keys] = $this->handOver($workspace, $actor, $member, $newAdmins, deactivated: null);

            $billed = $this->usage->memberBilled($workspace, $member->email) === true;
            $member->projects()->detach($workspace->projects()->pluck('id'));
            $this->groups->leaveAll($workspace, $member);
            $this->agents->revokeAllOf($member, $workspace);
            $member->tokens()->where('workspace_id', $workspace->id)->delete();
            $workspace->allMembers()->detach($member->id);
            $this->audit->log('member.removed', $member, [...array_filter(['role' => $role->value, 'new_admins' => $newAdmins ? array_intersect_key($newAdmins, array_flip($keys)) : null]), 'billed' => $billed], $workspace, $actor);
        });
    }

    /**
     * 5-D1, 5-R14, 5-R15: takes $member out of the workspace while keeping their row, roles and groups for reactivate(). Same rights,
     * last-Owner and sole-Admin rules as remove(), but nobody deactivates themselves. Revokes their agents and tokens here, ends
     * their support sessions, and signs them out everywhere (sessions aren't per workspace; they sign in again to their others).
     * Their groups stop giving them roles (5-R10) and their seat frees (5-D2).
     *
     * @param  array<string, string>  $newAdmins  project key => email, as remove()
     */
    public function deactivate(Workspace $workspace, User $actor, User $member, array $newAdmins = []): void
    {
        if ($actor->is($member)) {
            throw ValidationException::withMessages(['member' => "You can't deactivate yourself. Ask another Owner or Admin."]);
        }
        $this->entitlements->lockedAfter($workspace, $this->projectsOf($workspace, $member), function (Collection $projects) use ($workspace, $actor, $member, $newAdmins) {
            [$role, $keys] = $this->handOver($workspace, $actor, $member, $newAdmins);

            $billed = $this->usage->memberBilled($workspace, $member->email) === true;
            $workspace->members()->updateExistingPivot($member->id, ['deactivated_at' => now()]);
            $projects->each(fn (Project $project) => $this->groups->syncRoles($project, [$member->id]));
            $this->agents->revokeAllOf($member, $workspace, 'owner_deactivated');
            $member->tokens()->where('workspace_id', $workspace->id)->delete();
            SupportSession::where('workspace_id', $workspace->id)->where('target_user_id', $member->id)->whereNull('ended_at')->get()
                ->each(fn (SupportSession $session) => $this->support->end($session));
            // shortcut: only database sessions can be ended here; with another SESSION_DRIVER an open tab stays signed in
            // (still refused by every workspace check), so switch drivers only with a per-user session index.
            DB::table('sessions')->where('user_id', $member->id)->delete();
            $member->forceFill(['remember_token' => Str::random(60)])->save();
            $this->audit->log('member.deactivated', $member, [...array_filter(['role' => $role->value, 'new_admins' => $newAdmins ? array_intersect_key($newAdmins, array_flip($keys)) : null]), 'billed' => $billed], $workspace, $actor);
        });
    }

    /**
     * Brings a deactivated member back with their role, project rows and groups' roles; their agents and tokens stay revoked.
     * Needs a seat (5-D2): plan_limit when the workspace has none.
     */
    public function reactivate(Workspace $workspace, User $actor, User $member): void
    {
        // Their project rows and their groups' projects (id order) before the workspace row: syncRoles may insert project_user rows.
        $projects = fn () => Project::where('workspace_id', $workspace->id)->where(fn ($q) => $q
            ->whereIn('id', DB::table('project_user')->where('user_id', $member->id)->select('project_id'))
            ->orWhereIn('id', DB::table('group_project')->join('group_user', 'group_user.group_id', '=', 'group_project.group_id')
                ->where('group_user.user_id', $member->id)->select('group_project.project_id')))
            ->orderBy('id')->lockForUpdate()->get();
        $this->entitlements->lockedAfter($workspace, $projects, function (Collection $projects) use ($workspace, $actor, $member) {
            $role = $this->lockAndCheck($workspace, $actor, $member, false, 'member', deactivated: true);
            $before = $this->usage->people($workspace);

            $workspace->allMembers()->updateExistingPivot($member->id, ['deactivated_at' => null]);
            $projects->each(fn (Project $project) => $this->groups->syncRoles($project, [$member->id]));

            // Entitlements::ensurePerson's rule, counted from before they came back (they count already).
            $billed = $this->usage->memberBilled($workspace, $member->email) === true;
            $now = $before[strtolower($member->email)] ?? null;
            $billedCount = count(array_filter($before));
            if ($billed && $now !== true) {
                $this->entitlements->ensureCount($workspace, Entitlement::BilledUsers, $billedCount);
            } elseif (! $billed && $now === null) {
                $this->entitlements->ensureCount($workspace, Entitlement::Viewers, count($before) - $billedCount);
            }
            $this->audit->log('member.reactivated', $member, ['role' => $role->value, 'billed' => $billed], $workspace, $actor);
        });
    }

    /**
     * 5-R16: for each of $members (user id => count), how many of their open issues $viewer could reassign: in active projects
     * $viewer can edit. One project check and one grouped count, however many people.
     *
     * @param  iterable<User>  $members
     * @return array<int, int>
     */
    public function openIssueCounts(Workspace $workspace, iterable $members, User $viewer): array
    {
        $members = collect($members);
        if ($members->isEmpty()) {
            return [];
        }
        $editable = $viewer->accessibleProjects()->where('projects.workspace_id', $workspace->id)->active()->get()
            ->filter(fn (Project $project) => $viewer->can('contribute', $project))->modelKeys();
        $counts = $this->issues->query($viewer, null, ['assignee' => $members->pluck('email')->all(), 'category' => $this->openIssues($members->first())['category']])
            ->reorder()->whereIn('issues.project_id', $editable)->toBase()->select('issues.assignee_id')->selectRaw('count(*) as open')
            ->groupBy('issues.assignee_id')->pluck('open', 'assignee_id');

        return $members->mapWithKeys(fn (User $m) => [$m->id => (int) ($counts[$m->id] ?? 0)])->all();
    }

    /** 5-R16: step 4's bulk preview of moving a deactivated person's open issues to $to, as $actor (skips and versions come from there). */
    public function previewReassign(Workspace $workspace, User $actor, User $member, string $to): array
    {
        if (! $workspace->hasDeactivated($member->email)) {
            throw ValidationException::withMessages(['member' => "{$member->email} is not a deactivated member of {$workspace->name}."])->status(404);
        }
        if (! $workspace->members()->where('email', strtolower(trim($to)))->exists()) {
            $emails = $workspace->members()->orderBy('email')->limit(50)->pluck('email')->implode(', ');
            throw ValidationException::withMessages(['to' => "{$to} is not an active member of {$workspace->name}. Members: {$emails}."]);
        }

        return $this->bulk->preview($actor, ['filter' => $this->openIssues($member)], ['assignee' => $to]);
    }

    /**
     * Applies the previewed $items (key, version) that are still among $member's open issues, as one bulk edit with one Undo,
     * and logs issues.reassigned. Returns BulkEditService::apply's result.
     */
    public function reassign(Workspace $workspace, User $actor, User $member, string $to, array $items): array
    {
        $offered = array_column($this->previewReassign($workspace, $actor, $member, $to)['items'], 'key');
        $items = array_values(array_filter($items, fn (array $item) => in_array(strtoupper($item['key']), $offered, true)));
        $result = $this->bulk->apply($actor, $items, ['assignee' => $to], false);
        if ($result['applied']) {
            $this->audit->log('issues.reassigned', $member, ['count' => count($result['applied']), 'from' => $member->email, 'to' => strtolower(trim($to))], $workspace, $actor);
        }

        return $result;
    }

    /**
     * Account deletion leaves every workspace at once: revokes their agents and writes the member.removed (plus owner.removed for an
     * Owner) audit rows, with role and billed read before the rows cascade away, so Platform management's billing feed sees it (3-R21).
     * shortcut: the workspace rows aren't locked, so a concurrent role change can leave the row's role a moment stale; the caller checks sole Owners first.
     */
    public function deleteAccount(User $user): void
    {
        DB::transaction(function () use ($user) {
            // Lock their workspaces (id order) and re-check, so two Owners deleting at once can't both pass the page's check.
            $workspaces = Workspace::whereIn('id', $user->workspaces()->pluck('workspaces.id'))->orderBy('id')->lockForUpdate()->get();
            $this->ensureNotSoleOwner($user);
            foreach ($workspaces as $workspace) {
                $role = $workspace->members()->whereKey($user->id)->firstOrFail()->pivot->role;
                $billed = $this->usage->memberBilled($workspace, $user->email) === true;
                $this->agents->revokeAllOf($user, $workspace, 'owner_deleted');
                $this->audit->log('member.removed', $user, ['role' => $role, 'billed' => $billed], $workspace, $user);
                if ($role === WorkspaceRole::Owner->value) {
                    $this->audit->log('owner.removed', $user, ['from' => $role, 'to' => null], $workspace, $user);
                }
            }
            $user->delete();
        });
    }

    /** Spec 7.0b: a workspace Owner or Admin joins any project as its Admin (authorized by ProjectPolicy::join). */
    public function joinProjectAsAdmin(Project $project, User $actor): void
    {
        $this->memberships->add($project, $actor, ProjectRole::Admin);
        $this->audit->log('project.admin_joined', $project, [], $project->workspace()->first(), $actor);
    }

    /** E7: refuses while $user is the only Owner of a workspace. */
    public function ensureNotSoleOwner(User $user): void
    {
        if ($names = $this->soleOwnerOf($user)) {
            throw ValidationException::withMessages([
                'password' => 'You are the last Owner of '.implode(', ', $names).'. Make someone else an Owner or delete those workspaces first.',
            ]);
        }
    }

    /** E7: names of workspaces $user is the only Owner of; their account can't be deleted while this isn't empty. */
    public function soleOwnerOf(User $user): array
    {
        return $user->workspaces()->wherePivot('role', WorkspaceRole::Owner->value)
            ->withCount(['members as owner_count' => fn ($q) => $q->where('workspace_user.role', WorkspaceRole::Owner->value)])
            ->orderBy('name')->get()->where('owner_count', 1)->pluck('name')->all();
    }

    /** $member's projects in $workspace, locked in id order: lockedAfter's first step for remove() and deactivate(). */
    private function projectsOf(Workspace $workspace, User $member): Closure
    {
        // Their projects first (id order), then the workspace row: a new Admin's project_user row share-locks its project, and
        // group changes take projects before the workspace. The sole-Admin projects are among them.
        return fn () => Project::where('workspace_id', $workspace->id)
            ->whereIn('id', DB::table('project_user')->where('user_id', $member->id)->select('project_id'))->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * remove() and deactivate()'s checks under the locks: billed seats for new project Admins, rights, the last Owner, and a new
     * Admin for each project $member is the only Admin of (added here). Returns [$member's role, those project keys].
     *
     * @return array{0: WorkspaceRole, 1: list<string>}
     */
    private function handOver(Workspace $workspace, User $actor, User $member, array $newAdmins, ?bool $deactivated = false): array
    {
        // Spec 7.0c: new project admins who are Viewers become billed; the member's seat (if billed) frees one.
        $newlyBilled = collect($newAdmins)->filter()->map(fn ($e) => strtolower(trim($e)))->unique()
            ->reject(fn ($e) => $e === strtolower($member->email) || $this->usage->isBilled($workspace, $e) !== false)->count();
        $adding = $newlyBilled - ($this->usage->isBilled($workspace, $member->email) ? 1 : 0);
        if ($adding > 0) {
            $this->entitlements->ensure($workspace, Entitlement::BilledUsers, $adding);
        }

        $role = $this->lockAndCheck($workspace, $actor, $member, false, 'member', $deactivated);
        if ($role === WorkspaceRole::Owner) {
            $this->ensureAnotherOwner($workspace, $member, 'member');
        }

        $keys = $this->memberships->soleAdminProjectKeys($member, $workspace);
        $missing = array_values(array_diff($keys, array_keys(array_filter($newAdmins))));
        if ($missing) {
            throw ValidationException::withMessages([
                'new_admins' => "{$member->email} is the only admin of ".implode(', ', $missing).'. Pick a new admin for each first.',
            ]);
        }
        foreach ($keys as $key) {
            $admin = $workspace->members()->where('email', strtolower(trim($newAdmins[$key])))->first();
            if (! $admin || $admin->is($member)) {
                throw ValidationException::withMessages([
                    "new_admins.{$key}" => "Pick a member of {$workspace->name} other than {$member->email} as the new admin of {$key}.",
                ]);
            }
            $this->memberships->add($workspace->projects()->firstWhere('key', $key), $admin, ProjectRole::Admin);
        }

        return [$role, $keys];
    }

    /** 5-R16: open means To do or In progress; the same filter for the count, the preview and the apply. */
    private function openIssues(User $member): array
    {
        return ['assignee' => [$member->email], 'category' => [StatusCategory::ToDo->value, StatusCategory::InProgress->value]];
    }

    /**
     * Locks the workspace, then checks the rules on fresh roles; returns $member's current role. $deactivated: false finds an
     * active member, true a deactivated one (their kept role), null either.
     */
    private function lockAndCheck(Workspace $workspace, User $actor, User $member, bool $makesOwner, string $field, ?bool $deactivated = false): WorkspaceRole
    {
        Workspace::whereKey($workspace->id)->lockForUpdate()->first();
        $actorRole = $actor->workspaceRole($workspace);
        $rows = $deactivated ? $workspace->allMembers()->wherePivotNotNull('deactivated_at') : $workspace->allMembers();
        $memberRole = $deactivated === false
            ? $member->workspaceRole($workspace)
            : WorkspaceRole::tryFrom((string) $rows->whereKey($member->id)->value('workspace_user.role'));

        $deny = fn (string $message, int $status = 422) => ValidationException::withMessages([$field => $message])->status($status);
        if (! $memberRole) {
            throw $deny("{$member->email} is not a ".($deactivated ? 'deactivated ' : '')."member of {$workspace->name}.", 404);
        }
        $leaving = $field === 'member' && $actor->is($member);
        if (! $leaving && ! in_array($actorRole, [WorkspaceRole::Owner, WorkspaceRole::Admin], true)) {
            throw $deny("Only Owners and Admins of {$workspace->name} can do this.", 403);
        }
        if (! $leaving && ($makesOwner || $memberRole === WorkspaceRole::Owner) && $actorRole !== WorkspaceRole::Owner) {
            throw $deny(self::OWNERS_ONLY);
        }

        return $memberRole;
    }

    private function ensureAnotherOwner(Workspace $workspace, User $member, string $field): void
    {
        $others = $workspace->members()->wherePivot('role', WorkspaceRole::Owner->value)->whereKeyNot($member->id)->count();
        if ($others === 0) {
            throw ValidationException::withMessages([$field => self::LAST_OWNER]);
        }
    }
}
