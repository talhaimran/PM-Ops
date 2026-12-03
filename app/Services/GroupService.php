<?php

namespace App\Services;

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\Group;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Policies\ProjectPolicy;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.15 (5-D5, 5-R9, 5-R10): the only writer of groups, group_user and group_project, and (syncRoles) of
 * project_user.role: each person's role in a project is the highest of their direct role and their groups' roles.
 * Callers authorized manageGroups (Settings → Groups) or ProjectPolicy::manage (a project's groups).
 * Lock order (change()): the group row, then the group's project rows (id order), then the workspace row
 * (Entitlements::lockedAfter), then project_user rows.
 */
class GroupService
{
    public const NO_ADMIN = '%s must keep at least one admin. Make another member an admin first.';

    public const NO_ADMIN_ARCHIVED = '%s is archived and must keep at least one admin. Roles can\'t change there: an Owner can join it as Admin, or restore it first.';

    private const ARCHIVED_HINT = ' %s is archived: an Owner can join it as Admin, or restore it.';

    public function __construct(private Entitlements $entitlements, private WorkspaceUsage $usage, private AuditLogger $audit) {}

    /** @param array{name: string, handle: string} $data */
    public function create(Workspace $workspace, User $actor, array $data): Group
    {
        return DB::transaction(function () use ($workspace, $actor, $data) {
            $group = new Group(['name' => $data['name'], 'handle' => $data['handle']]);
            $group->workspace_id = $workspace->id;
            $group->save();
            $this->audit->log('group.created', $group, ['name' => $group->name, 'handle' => $group->handle], $workspace, $actor);

            return $group;
        });
    }

    /** @param array{name?: string, handle?: string} $data */
    public function update(Group $group, User $actor, array $data): Group
    {
        $group->fill($data);
        $changes = $group->getDirty();
        if ($changes) {
            DB::transaction(function () use ($group, $actor, $changes) {
                $from = array_intersect_key($group->getOriginal(), $changes);
                $group->save();
                $this->audit->log('group.updated', $group, ['from' => $from, 'to' => $changes], $this->workspace($group), $actor);
            });
        }

        return $group;
    }

    /** Its projects recompute their people's roles; refused if a project would lose its last Admin. */
    public function delete(Group $group, User $actor): void
    {
        $this->change($group, $actor, null, 'group', function (Group $group, Workspace $workspace) use ($actor) {
            $ids = $group->members()->pluck('users.id')->all();
            $this->audit->log('group.deleted', $group, ['name' => $group->name, 'handle' => $group->handle], $workspace, $actor);
            // shortcut: the FK clears issues.group_id (nullOnDelete) with no activity row or version bump, so an editor holding the old version sees no conflict; log and bump per issue if that matters.
            $group->delete();

            return $ids;
        });
    }

    /**
     * Adds workspace members by email (case-insensitive; someone already in is skipped). An address that isn't a member is a
     * 404 listing who is. Their roles on the group's projects follow, which may need billed seats.
     *
     * @param  list<string>  $emails
     */
    public function addMembers(Group $group, User $actor, array $emails): void
    {
        $this->change($group, $actor, null, 'emails', function (Group $group, Workspace $workspace) use ($actor, $emails) {
            $people = $this->people($workspace, $emails);
            $new = $people->whereNotIn('id', $group->members()->pluck('users.id'))->values();
            $group->members()->attach($new->modelKeys());
            foreach ($new as $user) {
                $this->audit->log('group.member_added', $user, ['group' => $group->handle], $workspace, $actor);
            }

            return $new->modelKeys();
        });
    }

    public function removeMember(Group $group, User $actor, User $member): void
    {
        $this->change($group, $actor, null, 'member', function (Group $group, Workspace $workspace) use ($actor, $member) {
            if (! $group->members()->detach($member->id)) {
                throw ValidationException::withMessages(['member' => "{$member->email} is not in @{$group->handle}."])->status(404);
            }
            $this->audit->log('group.member_removed', $member, ['group' => $group->handle], $workspace, $actor);

            return [$member->id];
        });
    }

    /** The member of $group with this user id; a 404 listing its people otherwise (never naming who the id is). */
    public function member(Group $group, int $userId): User
    {
        $member = $group->members()->find($userId);
        if ($member) {
            return $member;
        }
        $people = $group->members()->orderBy('email')->limit(50)->pluck('email')->implode(', ');

        throw ValidationException::withMessages(['member' => "That person is not in @{$group->handle}. People in it: ".($people ?: 'none').'.'])->status(404);
    }

    /** Spec 5-R9: project Admins add a group to their project with one role. */
    public function attach(Project $project, Group $group, ProjectRole $role, User $actor): void
    {
        $this->onProject($project, $group);
        $this->change($group, $actor, $project, 'group', function (Group $group, Workspace $workspace) use ($project, $role, $actor) {
            if ($group->projects()->whereKey($project->id)->exists()) {
                throw ValidationException::withMessages(['group' => "@{$group->handle} is already on {$project->key}. Change its role instead."]);
            }
            $group->projects()->attach($project->id, ['role' => $role->value]);
            $this->audit->log('project.group_added', $project, ['group' => $group->handle, 'role' => $role->value], $workspace, $actor);

            return $group->members()->pluck('users.id')->all();
        });
    }

    public function changeRole(Project $project, Group $group, ProjectRole $role, User $actor): void
    {
        $this->onProject($project, $group);
        $this->change($group, $actor, $project, 'group', function (Group $group, Workspace $workspace) use ($project, $role, $actor) {
            $from = $this->roleOn($project, $group);
            if ($from === $role->value) {
                return [];
            }
            $group->projects()->updateExistingPivot($project->id, ['role' => $role->value]);
            $this->audit->log('project.group_role_changed', $project, ['group' => $group->handle, 'from' => $from, 'to' => $role->value], $workspace, $actor);

            return $group->members()->pluck('users.id')->all();
        });
    }

    public function detach(Project $project, Group $group, User $actor): void
    {
        $this->onProject($project, $group);
        $this->change($group, $actor, $project, 'group', function (Group $group, Workspace $workspace) use ($project, $actor) {
            $role = $this->roleOn($project, $group);
            $group->projects()->detach($project->id);
            $this->audit->log('project.group_removed', $project, ['group' => $group->handle, 'role' => $role], $workspace, $actor);

            return $group->members()->pluck('users.id')->all();
        });
    }

    /** The group a handle (with or without @) names in $workspace; 404 listing its groups. */
    public function resolve(Workspace $workspace, string $handle): Group
    {
        $handle = strtolower(ltrim(trim($handle), '@'));
        $group = Group::where('workspace_id', $workspace->id)->where('handle', $handle)->first();
        if ($group) {
            return $group;
        }
        $handles = Group::where('workspace_id', $workspace->id)->orderBy('handle')->limit(50)->pluck('handle')->map(fn ($h) => "@{$h}")->implode(', ');

        throw ValidationException::withMessages(['group' => "No group @{$handle} in {$workspace->name}. Groups: ".($handles ?: 'none').'.'])->status(404);
    }

    /** 5-R11: someone leaving the workspace leaves its groups too (the caller removes their project rows). */
    public function leaveAll(Workspace $workspace, User $member): void
    {
        DB::table('group_user')->where('user_id', $member->id)
            ->whereIn('group_id', Group::where('workspace_id', $workspace->id)->select('id'))->delete();
    }

    /**
     * 5-D5: writes the effective role of $userIds in $project (highest of direct_role and their groups' roles), adding,
     * changing or removing the project_user row, in the caller's transaction. Group changes and MembershipService's
     * changeRole/remove hold the workspace row; reads are locking reads, so they see the latest rows whatever the snapshot.
     *
     * @param  list<int>  $userIds
     * @return list<array{user_id: int, from: ?string, to: ?string}> what changed
     */
    public function syncRoles(Project $project, array $userIds): array
    {
        if (! $userIds) {
            return [];
        }
        $rows = DB::table('project_user')->where('project_id', $project->id)->whereIn('user_id', $userIds)
            ->lockForUpdate()->get(['user_id', 'role', 'direct_role'])->keyBy('user_id');
        $groupRoles = DB::table('group_project')->join('group_user', 'group_user.group_id', '=', 'group_project.group_id')
            ->where('group_project.project_id', $project->id)->whereIn('group_user.user_id', $userIds)
            // 5-R10: a deactivated person keeps only their direct role until Reactivate recomputes them.
            ->whereNotExists(fn ($q) => $q->from('workspace_user')->whereColumn('workspace_user.user_id', 'group_user.user_id')
                ->where('workspace_user.workspace_id', $project->workspace_id)->whereNotNull('workspace_user.deactivated_at'))
            ->sharedLock()->get(['group_user.user_id', 'group_project.role'])->groupBy('user_id');

        $changes = [];
        foreach (array_unique($userIds) as $id) {
            $row = $rows[$id] ?? null;
            $to = ProjectRole::highest([$row?->direct_role, ...($groupRoles[$id] ?? collect())->pluck('role')])?->value;
            if ($to === $row?->role) {
                continue;
            }
            $query = DB::table('project_user')->where('project_id', $project->id)->where('user_id', $id);
            match (true) {
                $to === null => $query->delete(),
                $row === null => DB::table('project_user')->insert(['project_id' => $project->id, 'user_id' => $id, 'role' => $to, 'created_at' => now(), 'updated_at' => now()]),
                default => $query->update(['role' => $to, 'updated_at' => now()]),
            };
            $changes[] = ['user_id' => $id, 'from' => $row?->role, 'to' => $to];
        }

        return $changes;
    }

    /**
     * Runs $write and refuses (it throws, so the caller's transaction saves nothing) if a project in $projectIds that had
     * an Admin has none after it. The error goes on $field and names the projects.
     */
    public function keepingAdmins(array $projectIds, string $field, Closure $write): mixed
    {
        // 5-D1: a deactivated Admin manages nothing, so they don't keep a project managed.
        $admins = fn () => DB::table('project_user')->whereIn('project_id', $projectIds)->where('role', ProjectRole::Admin->value)->whereNotExists(Project::deactivatedRow());
        // Locked, so two changes removing different Admins can't both pass.
        $before = $admins()->lockForUpdate()->pluck('project_id')->unique();
        $result = $write();
        $lost = $before->diff($admins()->pluck('project_id'));
        if ($lost->isNotEmpty()) {
            $projects = Project::whereKey($lost->all())->orderBy('key')->get();
            $message = sprintf(self::NO_ADMIN, $projects->pluck('key')->implode(', '));
            // Roles can't change on an archived project, so "make another member an admin" is no way out there.
            if ($archived = $projects->reject->isWritable()->pluck('key')->implode(', ')) {
                $message = $projects->contains->isWritable() ? $message.sprintf(self::ARCHIVED_HINT, $archived) : sprintf(self::NO_ADMIN_ARCHIVED, $archived);
            }
            throw ValidationException::withMessages([$field => $message]);
        }

        return $result;
    }

    /**
     * One group change: holds the group row, its projects (id order) and then the workspace row, runs $write (which returns the people whose roles it
     * may change), and recomputes them on $project (or on every project the group is on). Refused, with nothing saved,
     * when it would take a billed seat the plan doesn't have (plan_limit) or leave a project without an Admin.
     * Role changes it causes are logged as project.member_* rows with via_group (5-R20).
     */
    private function change(Group $group, User $actor, ?Project $project, string $field, Closure $write): void
    {
        $workspace = $this->workspace($group);
        // Lock order: the group row, then its projects (id order), then the workspace row. The inserts below share-lock
        // their project rows (foreign keys), and archive/restore take a project before the workspace.
        $this->entitlements->lockedAfter($workspace, function () use ($group, $project) {
            $group = Group::whereKey($group->id)->lockForUpdate()->firstOrFail();
            $projects = Project::query()
                ->when($project, fn ($q) => $q->whereKey($project->id), fn ($q) => $q->whereIn('id', DB::table('group_project')->where('group_id', $group->id)->select('project_id')))
                ->orderBy('id')->lockForUpdate()->get();
            if ($project) {
                // Re-checked under the lock: an archive can't slip in between (5-R2).
                ProjectPolicy::ensureWritable($projects->first() ?? throw (new ModelNotFoundException)->setModel(Project::class));
            }

            return [$group, $projects];
        }, fn ($locked) => $this->recompute($locked[0], $locked[1], $actor, $field, $write, $workspace));
    }

    /** change()'s work under its locks: the write, the role sync, the last-Admin and billed-seat checks, and the audit. */
    private function recompute(Group $group, EloquentCollection $projects, User $actor, string $field, Closure $write, Workspace $workspace): void
    {
        // Only with a billed limit: counting people with pending invitations takes more queries.
        $limited = $this->entitlements->get($workspace, Entitlement::BilledUsers) !== null;
        $counted = $limited ? $this->usage->people($workspace) : [];
        $before = $this->usage->people($workspace, withInvitations: false);

        $changes = $this->keepingAdmins($projects->modelKeys(), $field, function () use ($write, $group, $workspace, $projects) {
            $userIds = $write($group, $workspace);

            // shortcut: two queries per project the group is on; batch them if groups reach hundreds of projects.
            return $projects->flatMap(fn (Project $p) => array_map(fn ($c) => [...$c, 'project' => $p], $this->syncRoles($p, $userIds)))->all();
        });

        if ($limited) {
            $now = $this->usage->people($workspace);
            $turned = count(array_filter($now, fn ($billed, $email) => $billed && ! ($counted[$email] ?? false), ARRAY_FILTER_USE_BOTH));
            if ($turned) {
                $this->entitlements->ensureCount($workspace, Entitlement::BilledUsers, count(array_filter($counted)), $turned);
            }
        }
        $this->auditChanges($changes, $group, $workspace, $actor, $before);
    }

    /** 5-R20: billed_before/after per person over the whole change; their first row carries the flip, as if made one at a time. */
    private function auditChanges(array $changes, Group $group, Workspace $workspace, User $actor, array $before): void
    {
        if (! $changes) {
            return;
        }
        $after = $this->usage->people($workspace, withInvitations: false);
        $users = User::whereKey(array_column($changes, 'user_id'))->get()->keyBy('id');
        $seen = [];
        foreach ($changes as ['user_id' => $id, 'from' => $from, 'to' => $to, 'project' => $project]) {
            $user = $users[$id];
            $email = strtolower($user->email);
            $billedAfter = $after[$email] ?? false;
            $billedBefore = isset($seen[$id]) ? $billedAfter : ($before[$email] ?? false);
            $seen[$id] = true;
            [$action, $roles] = match (true) {
                $from === null => ['project.member_added', ['role' => $to]],
                $to === null => ['project.member_removed', ['role' => $from]],
                default => ['project.member_role_changed', ['from' => $from, 'to' => $to]],
            };
            $this->audit->log($action, $user, [
                'project' => $project->key, 'user_id' => $id, 'email' => $user->email, ...$roles,
                'billed_before' => $billedBefore, 'billed_after' => $billedAfter, 'via_group' => $group->handle,
            ], $workspace, $actor);
        }
    }

    /** @return Collection<int, User> the workspace members with these emails; 404 naming the rest and listing who is in it */
    private function people(Workspace $workspace, array $emails): Collection
    {
        $emails = collect($emails)->map(fn ($e) => strtolower(trim($e)))->unique();
        $users = $workspace->members()->whereIn('email', $emails)->get(['users.id', 'users.email']);
        $missing = $emails->diff($users->map(fn (User $u) => strtolower($u->email)));
        if ($missing->isNotEmpty()) {
            $known = $workspace->members()->orderBy('email')->limit(50)->pluck('email')->implode(', ');

            throw ValidationException::withMessages([
                'emails' => "No one in {$workspace->name} has the email {$missing->implode(', ')}. People: {$known}.",
            ])->status(404);
        }

        return $users;
    }

    /** A group of another workspace is a 404 (an archived project is refused under the lock in change()). */
    private function onProject(Project $project, Group $group): void
    {
        if ($group->workspace_id !== $project->workspace_id) {
            throw ValidationException::withMessages(['group' => 'That group was not found.'])->status(404);
        }
    }

    private function roleOn(Project $project, Group $group): string
    {
        $role = $group->projects()->whereKey($project->id)->first()?->pivot->role;
        if (! $role) {
            $on = Group::visibleIn($project)->orderBy('handle')->pluck('handle')->map(fn ($h) => "@{$h}")->implode(', ');

            throw ValidationException::withMessages(['group' => "@{$group->handle} is not on {$project->key}. Groups on {$project->key}: ".($on ?: 'none').'.'])->status(404);
        }

        return $role;
    }

    private function workspace(Group $group): Workspace
    {
        $current = app(CurrentWorkspace::class);

        return $current->id() === $group->workspace_id ? $current->get() : Workspace::findOrFail($group->workspace_id);
    }
}
