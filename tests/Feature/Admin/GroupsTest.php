<?php

use App\Enums\AgentLevel;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Exceptions\PlanLimitReached;
use App\Models\AuditLog;
use App\Models\Group;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Services\CurrentWorkspace;
use App\Services\Entitlements;
use App\Services\GroupService;
use App\Services\MembershipService;
use App\Services\ProjectService;
use App\Services\WorkspaceMemberService;
use App\Services\WorkspaceUsage;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Spec 7.15, 5-D5, 5-R9..5-R11, 5-R20: user groups give project roles; the effective role is written into project_user.

const NO_ADMIN = 'WEB must keep at least one admin. Make another member an admin first.';

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Olive Owner', 'email' => 'olive@example.com']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
});

/** A workspace Member of the current workspace, in no project. */
function grpPerson(string $name): User
{
    $user = User::factory()->create(['name' => ucfirst($name), 'email' => "{$name}@example.com"]);
    $workspace = app(CurrentWorkspace::class)->get();
    $workspace->addMember($user, WorkspaceRole::Member);
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();

    return $user;
}

/** Creates a group through Settings → Groups as the Owner, with these people in it. */
function grpMake($t, string $handle, array $people = []): Group
{
    $t->actingAs($t->owner)->post(w('/settings/groups'), ['name' => ucfirst($handle), 'handle' => $handle])->assertSessionHasNoErrors();
    $group = Group::where('workspace_id', app(CurrentWorkspace::class)->id())->where('handle', $handle)->sole();
    if ($people) {
        $t->actingAs($t->owner)->post(w("/settings/groups/{$group->id}/members"), ['emails' => array_map(fn (User $u) => $u->email, $people)])->assertSessionHasNoErrors();
    }

    return $group;
}

function grpAttach($t, string $key, Group $group, string $role, ?User $as = null)
{
    return $t->actingAs($as ?? $t->owner)->post(w("/projects/{$key}/groups"), ['group' => $group->handle, 'role' => $role]);
}

function grpRole(Project $project, User $user): ?string
{
    return $project->fresh()->roleFor($user)?->value;
}

test('Owners and Admins create, rename and delete groups and add and remove people; workspace Members cannot', function () {
    $admin = grpPerson('adam');
    $this->ws->members()->updateExistingPivot($admin->id, ['role' => WorkspaceRole::Admin->value]);
    $alice = grpPerson('alice');

    $this->actingAs($alice)->get(w('/settings/groups'))->assertForbidden();
    $this->actingAs($alice)->post(w('/settings/groups'), ['name' => 'Design', 'handle' => 'design'])->assertForbidden();
    expect(Group::count())->toBe(0);

    $this->actingAs($admin)->post(w('/settings/groups'), ['name' => 'Design', 'handle' => 'design'])->assertRedirect()->assertSessionHasNoErrors();
    $group = Group::sole();
    expect($group->workspace_id)->toBe($this->ws->id);

    $this->actingAs($alice)->patch(w("/settings/groups/{$group->id}"), ['name' => 'X', 'handle' => 'x-team'])->assertForbidden();
    $this->actingAs($alice)->post(w("/settings/groups/{$group->id}/members"), ['emails' => [$alice->email]])->assertForbidden();
    $this->actingAs($alice)->delete(w("/settings/groups/{$group->id}"))->assertForbidden();

    $this->actingAs($admin)->patch(w("/settings/groups/{$group->id}"), ['name' => 'Product design', 'handle' => 'product'])->assertSessionHasNoErrors();
    // Emails match whatever their case; someone already in is left alone.
    $this->actingAs($admin)->post(w("/settings/groups/{$group->id}/members"), ['emails' => ['ALICE@example.com', $admin->email]])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post(w("/settings/groups/{$group->id}/members"), ['emails' => [$admin->email]])->assertSessionHasNoErrors();
    expect($group->members()->orderBy('email')->pluck('email')->all())->toBe(['adam@example.com', 'alice@example.com']);

    // Someone outside the workspace is refused, naming the address; nothing is added.
    $this->actingAs($admin)->post(w("/settings/groups/{$group->id}/members"), ['emails' => ['nobody@example.com', 'olive@example.com']])
        ->assertSessionHasErrors(['emails' => 'No one in Acme has the email nobody@example.com. People: adam@example.com, alice@example.com, olive@example.com.']);
    expect($group->members()->count())->toBe(2);

    $this->actingAs($alice)->delete(w("/settings/groups/{$group->id}/members/{$admin->id}"))->assertForbidden();
    $this->actingAs($admin)->delete(w("/settings/groups/{$group->id}/members/{$alice->id}"))->assertSessionHasNoErrors();
    // Someone not in the group is refused, listing who is.
    $this->actingAs($admin)->delete(w("/settings/groups/{$group->id}/members/{$alice->id}"))
        ->assertSessionHasErrors(['member' => 'That person is not in @product. People in it: adam@example.com.']);

    $this->actingAs($admin)->get(w('/settings/groups'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Settings/Groups')
        ->has('groups', 1)
        ->where('groups.0.handle', 'product')
        ->where('groups.0.name', 'Product design')
        ->where('groups.0.members.0.email', 'adam@example.com')
        ->where('groups.0.projects', []));

    $this->actingAs($admin)->delete(w("/settings/groups/{$group->id}"))->assertSessionHasNoErrors();
    expect(Group::count())->toBe(0)->and(DB::table('group_user')->count())->toBe(0);

    expect(AuditLog::where('action', 'group.created')->sole()->metadata)->toEqual(['name' => 'Design', 'handle' => 'design'])
        ->and(AuditLog::where('action', 'group.updated')->sole()->metadata)->toEqual([
            'from' => ['name' => 'Design', 'handle' => 'design'], 'to' => ['name' => 'Product design', 'handle' => 'product'],
        ])
        ->and(AuditLog::where('action', 'group.member_added')->orderBy('target_label')->pluck('target_label')->all())->toBe(['adam@example.com', 'alice@example.com'])
        ->and(AuditLog::where('action', 'group.member_added')->first()->metadata)->toEqual(['group' => 'product'])
        ->and(AuditLog::where('action', 'group.member_removed')->sole()->target_label)->toBe('alice@example.com')
        ->and(AuditLog::where('action', 'group.deleted')->sole()->metadata)->toEqual(['name' => 'Product design', 'handle' => 'product']);
});

test('handles are 2 to 30 lowercase letters, digits or hyphens starting with a letter, and unique in the workspace', function () {
    $design = grpMake($this, 'design');

    foreach (['Design', 'd', '1design', 'de_sign', 'design!', '-design', 'a'.str_repeat('b', 30), ''] as $bad) {
        $this->actingAs($this->owner)->post(w('/settings/groups'), ['name' => 'X', 'handle' => $bad])->assertSessionHasErrors('handle');
    }
    $this->actingAs($this->owner)->post(w('/settings/groups'), ['name' => 'X', 'handle' => 'Design'])
        ->assertSessionHasErrors(['handle' => 'A handle is 2 to 30 lowercase letters, digits or hyphens, starting with a letter (like design-team).']);
    $this->actingAs($this->owner)->post(w('/settings/groups'), ['name' => 'X', 'handle' => 'design'])
        ->assertSessionHasErrors(['handle' => 'Another group in this workspace already has the handle @design.']);
    $this->actingAs($this->owner)->post(w('/settings/groups'), ['name' => '', 'handle' => 'qa'])->assertSessionHasErrors('name');
    $this->actingAs($this->owner)->post(w('/settings/groups'), ['name' => str_repeat('x', 41), 'handle' => 'qa'])->assertSessionHasErrors('name');
    expect(Group::count())->toBe(1);

    // The shortest and longest handles; a rename can keep its own handle.
    $this->actingAs($this->owner)->post(w('/settings/groups'), ['name' => 'QA', 'handle' => 'qa'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(w('/settings/groups'), ['name' => 'Long', 'handle' => 'a'.str_repeat('b-9', 9).'zz'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->patch(w("/settings/groups/{$design->id}"), ['name' => 'Designers', 'handle' => 'design'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->patch(w("/settings/groups/{$design->id}"), ['name' => 'Designers', 'handle' => 'qa'])->assertSessionHasErrors('handle');
    expect(Group::count())->toBe(3)->and($design->fresh()->handle)->toBe('design');

    // Another workspace may use the same handle.
    $other = User::factory()->create();
    $beta = makeWorkspace($other, 'beta');
    $this->actingAs($other)->post('/beta/settings/groups', ['name' => 'Design', 'handle' => 'design'])->assertSessionHasNoErrors();
    expect(Group::where('workspace_id', $beta->id)->pluck('handle')->all())->toBe(['design']);
});

test('someone who may not manage groups is refused before any handle is checked, so taken handles stay unknown', function () {
    $design = grpMake($this, 'design');
    $alice = grpPerson('alice');

    $this->actingAs($alice)->post(w('/settings/groups'), ['name' => 'X', 'handle' => 'design'])->assertForbidden()->assertSessionHasNoErrors();
    $this->actingAs($alice)->post(w('/settings/groups'), ['name' => 'X', 'handle' => 'Not Valid'])->assertForbidden();
    $this->actingAs($alice)->patch(w("/settings/groups/{$design->id}"), ['name' => 'X', 'handle' => 'design'])->assertForbidden()->assertSessionHasNoErrors();
    expect(Group::count())->toBe(1)->and($design->fresh()->name)->toBe('Design');
});

test('a group gives its people the project role: a group Member can create issues, a group Viewer can only look', function () {
    [$alice, $bob] = [grpPerson('alice'), grpPerson('bob')];
    $makers = grpMake($this, 'makers', [$alice]);
    $lookers = grpMake($this, 'lookers', [$bob]);
    $this->actingAs($alice)->get(w('/projects/WEB'))->assertForbidden();

    grpAttach($this, 'WEB', $makers, 'member')->assertSessionHasNoErrors();
    grpAttach($this, 'WEB', $lookers, 'viewer')->assertSessionHasNoErrors();

    expect(grpRole($this->web, $alice))->toBe('member')->and(grpRole($this->web, $bob))->toBe('viewer')
        ->and($alice->accessibleProjects()->pluck('key')->all())->toBe(['WEB'])
        // Given by a group only: no direct role.
        ->and(DB::table('project_user')->where('user_id', $alice->id)->value('direct_role'))->toBeNull();

    $this->actingAs($alice)->post(w('/projects/WEB/issues'), ['title' => 'From a group', 'assignee' => $bob->email])->assertSessionHasNoErrors();
    expect(Issue::where('title', 'From a group')->sole()->assignee_id)->toBe($bob->id);
    $this->actingAs($bob)->get(w('/projects/WEB'))->assertOk();
    $this->actingAs($bob)->post(w('/projects/WEB/issues'), ['title' => 'Nope'])->assertForbidden();

    // A group already on the project is refused (change its role instead); an unknown handle lists the workspace's groups.
    grpAttach($this, 'WEB', $makers, 'admin')->assertSessionHasErrors(['group' => '@makers is already on WEB. Change its role instead.']);
    $this->actingAs($this->owner)->post(w('/projects/WEB/groups'), ['group' => '@nope', 'role' => 'member'])
        ->assertSessionHasErrors(['group' => 'No group @nope in Acme. Groups: @lookers, @makers.']);
    // A leading @ is accepted.
    $qa = grpMake($this, 'qa');
    $this->actingAs($this->owner)->post(w('/projects/WEB/groups'), ['group' => '@qa', 'role' => 'viewer'])->assertSessionHasNoErrors();
    expect(DB::table('group_project')->where('group_id', $qa->id)->value('role'))->toBe('viewer');
});

test('two groups with different roles and a direct Viewer role: the highest wins, and taking one away falls back to the next', function () {
    $alice = grpPerson('alice');
    app(MembershipService::class)->add($this->web, $alice, ProjectRole::Viewer);
    $design = grpMake($this, 'design', [$alice]);
    $leads = grpMake($this, 'leads', [$alice]);

    grpAttach($this, 'WEB', $design, 'member')->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('member');
    grpAttach($this, 'WEB', $leads, 'admin')->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('admin')
        ->and(DB::table('project_user')->where('user_id', $alice->id)->value('direct_role'))->toBe('viewer');

    $this->actingAs($this->owner)->delete(w("/projects/WEB/groups/{$leads->id}"))->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('member');
    $this->actingAs($this->owner)->delete(w("/projects/WEB/groups/{$design->id}"))->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('viewer');

    // The same through group membership: leaving a group falls back too.
    grpAttach($this, 'WEB', $leads, 'admin')->assertSessionHasNoErrors();
    grpAttach($this, 'WEB', $design, 'member')->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->delete(w("/settings/groups/{$leads->id}/members/{$alice->id}"))->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('member');
    // Lowering a group's role lowers its people, not below their direct role.
    $this->actingAs($this->owner)->patch(w("/projects/WEB/groups/{$design->id}"), ['role' => 'viewer'])->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('viewer');
    $this->actingAs($this->owner)->delete(w("/settings/groups/{$design->id}/members/{$alice->id}"))->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('viewer');
});

test('a direct role and a group role: the person keeps the higher, and removing the direct role falls back to the group', function () {
    $alice = grpPerson('alice');
    $design = grpMake($this, 'design', [$alice]);
    grpAttach($this, 'WEB', $design, 'member')->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->patch(w("/projects/WEB/members/{$alice->id}"), ['role' => 'admin'])->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('admin');
    $this->actingAs($this->owner)->patch(w("/projects/WEB/members/{$alice->id}"), ['role' => 'viewer'])->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('member')
        ->and(DB::table('project_user')->where('user_id', $alice->id)->value('direct_role'))->toBe('viewer');

    // Removing her takes away the direct role only; the group's stays.
    $this->actingAs($this->owner)->delete(w("/projects/WEB/members/{$alice->id}"))->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('member')
        ->and(DB::table('project_user')->where('user_id', $alice->id)->value('direct_role'))->toBeNull();
    // With no direct role left, removing her is refused and says why.
    $this->actingAs($this->owner)->delete(w("/projects/WEB/members/{$alice->id}"))
        ->assertSessionHasErrors(['member' => 'alice@example.com is in WEB through @design. Take them out of the group, or take the group off WEB.']);

    $this->actingAs($this->owner)->delete(w("/projects/WEB/groups/{$design->id}"))->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBeNull();
});

test('a group that would take the workspace past its billed seats is refused with plan_limit, and nothing is saved', function () {
    $usage = app(WorkspaceUsage::class);
    [$ann, $ben, $cat] = [grpPerson('ann'), grpPerson('ben'), grpPerson('cat')];
    $trio = grpMake($this, 'trio', [$ann, $ben, $cat]);
    // Olive (Owner) is billed: one seat left.
    app(Entitlements::class)->set($this->ws, Entitlement::BilledUsers, '2', 'override');
    expect($usage->billedUsers($this->ws))->toBe(1);

    grpAttach($this, 'WEB', $trio, 'member')->assertSessionHasErrors('plan_limit');
    expect(DB::table('group_project')->count())->toBe(0)
        ->and($this->web->members()->pluck('email')->all())->toBe(['olive@example.com'])
        ->and(AuditLog::where('action', 'project.group_added')->count())->toBe(0)
        // The refusal itself is logged (no outer transaction rolls it back).
        ->and(AuditLog::where('action', 'plan_limit.reached')->count())->toBe(1);
    expect(fn () => app(GroupService::class)->attach($this->web, $trio, ProjectRole::Admin, $this->owner))->toThrow(PlanLimitReached::class);

    // As Viewers they take no billed seat.
    grpAttach($this, 'WEB', $trio, 'viewer')->assertSessionHasNoErrors();
    expect($usage->billedUsers($this->ws))->toBe(1)->and($this->web->members()->count())->toBe(4);

    // Raising the group's role needs the seats too.
    $this->actingAs($this->owner)->patch(w("/projects/WEB/groups/{$trio->id}"), ['role' => 'member'])->assertSessionHasErrors('plan_limit');
    expect(DB::table('group_project')->value('role'))->toBe('viewer')->and(grpRole($this->web, $ann))->toBe('viewer');

    // Someone already billed elsewhere needs no new seat.
    $ops = makeProject($this->owner, 'OPS', 'Operations');
    app(Entitlements::class)->set($this->ws, Entitlement::BilledUsers, '4', 'override');
    app(MembershipService::class)->add($ops, $ann, ProjectRole::Member);
    expect($usage->billedUsers($this->ws))->toBe(2);
    $this->actingAs($this->owner)->patch(w("/projects/WEB/groups/{$trio->id}"), ['role' => 'member'])->assertSessionHasNoErrors();
    expect($usage->billedUsers($this->ws))->toBe(4);

    // Adding a fourth person to a Member group on a full workspace.
    $dan = grpPerson('dan');
    $this->actingAs($this->owner)->post(w("/settings/groups/{$trio->id}/members"), ['emails' => [$dan->email]])->assertSessionHasErrors('plan_limit');
    expect($trio->members()->count())->toBe(3)->and(grpRole($this->web, $dan))->toBeNull();

    // Taking the group off frees the seats (they are Viewers again, or nothing).
    $this->actingAs($this->owner)->delete(w("/projects/WEB/groups/{$trio->id}"))->assertSessionHasNoErrors();
    expect($usage->billedUsers($this->ws))->toBe(2);
});

test('a group change that would leave a project without an Admin is refused, naming the project', function () {
    $alice = grpPerson('alice');
    $leads = grpMake($this, 'leads', [$alice]);
    grpAttach($this, 'WEB', $leads, 'admin')->assertSessionHasNoErrors();
    // Olive leaves: Alice, an Admin through @leads, is now WEB's only Admin.
    $this->actingAs($this->owner)->delete(w("/projects/WEB/members/{$this->owner->id}"))->assertSessionHasNoErrors();
    expect(grpRole($this->web, $this->owner))->toBeNull();

    $this->actingAs($alice)->delete(w("/projects/WEB/groups/{$leads->id}"))->assertSessionHasErrors(['group' => NO_ADMIN]);
    $this->actingAs($alice)->patch(w("/projects/WEB/groups/{$leads->id}"), ['role' => 'member'])->assertSessionHasErrors(['group' => NO_ADMIN]);
    $this->actingAs($this->owner)->delete(w("/settings/groups/{$leads->id}/members/{$alice->id}"))->assertSessionHasErrors(['member' => NO_ADMIN]);
    $this->actingAs($this->owner)->delete(w("/settings/groups/{$leads->id}"))->assertSessionHasErrors(['group' => NO_ADMIN]);
    // Her direct role was never Admin, so lowering it is fine: the group keeps her Admin.
    $this->actingAs($alice)->patch(w("/projects/WEB/members/{$alice->id}"), ['role' => 'viewer'])->assertSessionHasNoErrors();

    expect(grpRole($this->web, $alice))->toBe('admin')
        ->and(Group::whereKey($leads->id)->exists())->toBeTrue()
        ->and(DB::table('group_project')->value('role'))->toBe('admin')
        ->and($leads->members()->pluck('email')->all())->toBe(['alice@example.com'])
        ->and(app(MembershipService::class)->soleAdminProjectKeys($alice, $this->ws))->toBe(['WEB']);

    // With another Admin the group can go.
    $this->actingAs($alice)->patch(w("/projects/WEB/members/{$alice->id}"), ['role' => 'admin'])->assertSessionHasNoErrors();
    $this->actingAs($alice)->delete(w("/projects/WEB/groups/{$leads->id}"))->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBe('admin');
});

test('on an archived project the last-Admin refusal says how out', function () {
    $alice = grpPerson('alice');
    $leads = grpMake($this, 'leads', [$alice]);
    grpAttach($this, 'WEB', $leads, 'admin')->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->delete(w("/projects/WEB/members/{$this->owner->id}"))->assertSessionHasNoErrors();
    app(ProjectService::class)->archive($this->web, $alice);

    $this->actingAs($this->owner)->delete(w("/settings/groups/{$leads->id}"))
        ->assertSessionHasErrors(['group' => "WEB is archived and must keep at least one admin. Roles can't change there: an Owner can join it as Admin, or restore it first."]);
    expect(grpRole($this->web, $alice))->toBe('admin');
});

test('Settings Groups marks a deactivated person', function () {
    $alice = grpPerson('alice');
    $bob = grpPerson('bob');
    grpMake($this, 'design', [$alice, $bob]);
    app(WorkspaceMemberService::class)->deactivate($this->ws, $this->owner, $alice);

    $this->actingAs($this->owner)->get(w('/settings/groups'))->assertInertia(fn (Assert $p) => $p
        ->where('groups.0.members.0.email', 'alice@example.com')->where('groups.0.members.0.deactivated', true)
        ->where('groups.0.members.1.deactivated', false));
});

test('only project Admins, and workspace Owners and Admins who joined, add a group to a project; an archived project refuses', function () {
    $member = grpPerson('mia');
    app(MembershipService::class)->add($this->web, $member, ProjectRole::Member);
    $wsAdmin = grpPerson('wes');
    $this->ws->members()->updateExistingPivot($wsAdmin->id, ['role' => WorkspaceRole::Admin->value]);
    $design = grpMake($this, 'design');

    grpAttach($this, 'WEB', $design, 'viewer', $member)->assertForbidden();
    grpAttach($this, 'WEB', $design, 'viewer', $wsAdmin)->assertForbidden();
    expect(DB::table('group_project')->count())->toBe(0);
    $this->actingAs($wsAdmin)->post(w('/projects/WEB/join'))->assertRedirect();
    grpAttach($this, 'WEB', $design, 'viewer', $wsAdmin)->assertSessionHasNoErrors();
    $this->actingAs($member)->patch(w("/projects/WEB/groups/{$design->id}"), ['role' => 'admin'])->assertForbidden();
    $this->actingAs($member)->delete(w("/projects/WEB/groups/{$design->id}"))->assertForbidden();

    $qa = grpMake($this, 'qa');
    app(ProjectService::class)->archive($this->web, $this->owner);
    grpAttach($this, 'WEB', $qa, 'viewer')->assertForbidden();
    $this->actingAs($this->owner)->patch(w("/projects/WEB/groups/{$design->id}"), ['role' => 'admin'])->assertForbidden();
    $this->actingAs($this->owner)->delete(w("/projects/WEB/groups/{$design->id}"))->assertForbidden();
    expect(fn () => app(GroupService::class)->attach($this->web->fresh(), $qa, ProjectRole::Viewer, $this->owner))->toThrow(Exception::class, 'WEB is archived. Restore it to make changes.');
    expect(DB::table('group_project')->pluck('role')->all())->toBe(['viewer']);
});

test('deleting a group recomputes every project it was on', function () {
    $ops = makeProject($this->owner, 'OPS', 'Operations');
    [$alice, $bob] = [grpPerson('alice'), grpPerson('bob')];
    app(MembershipService::class)->add($this->web, $bob, ProjectRole::Viewer);
    $design = grpMake($this, 'design', [$alice, $bob]);
    grpAttach($this, 'WEB', $design, 'member')->assertSessionHasNoErrors();
    grpAttach($this, 'OPS', $design, 'admin')->assertSessionHasNoErrors();
    expect([grpRole($this->web, $alice), grpRole($ops, $alice), grpRole($this->web, $bob), grpRole($ops, $bob)])->toBe(['member', 'admin', 'member', 'admin']);

    $this->actingAs($this->owner)->delete(w("/settings/groups/{$design->id}"))->assertSessionHasNoErrors();

    expect([grpRole($this->web, $alice), grpRole($ops, $alice), grpRole($this->web, $bob), grpRole($ops, $bob)])->toBe([null, null, 'viewer', null])
        ->and(DB::table('group_project')->count())->toBe(0)
        ->and(DB::table('group_user')->count())->toBe(0)
        ->and(AuditLog::where('action', 'project.member_removed')->where('metadata->via_group', 'design')->count())->toBe(3)
        // The last row: the delete's (attaching the group raised Bob first).
        ->and(AuditLog::where('action', 'project.member_role_changed')->where('metadata->via_group', 'design')->latest('id')->first()->metadata)->toEqual([
            'project' => 'WEB', 'user_id' => $bob->id, 'email' => 'bob@example.com', 'from' => 'member', 'to' => 'viewer',
            'billed_before' => true, 'billed_after' => false, 'via_group' => 'design',
        ]);
});

test('removing someone from the workspace takes them out of every group there, and no group brings them back', function () {
    $alice = grpPerson('alice');
    $design = grpMake($this, 'design', [$alice]);
    grpAttach($this, 'WEB', $design, 'member')->assertSessionHasNoErrors();
    // Her group in another workspace stays.
    $other = User::factory()->create();
    $beta = makeWorkspace($other, 'beta');
    $beta->addMember($alice, WorkspaceRole::Member);
    $betaGroup = app(GroupService::class)->create($beta, $other, ['name' => 'Beta', 'handle' => 'beta']);
    app(GroupService::class)->addMembers($betaGroup, $other, [$alice->email]);
    useWorkspace($this->ws, $this->owner);

    $this->actingAs($this->owner)->delete(w("/settings/members/{$alice->id}"))->assertSessionHasNoErrors();

    expect($design->members()->count())->toBe(0)->and(grpRole($this->web, $alice))->toBeNull()
        ->and($betaGroup->members()->pluck('email')->all())->toBe(['alice@example.com']);
    $this->actingAs($this->owner)->patch(w("/projects/WEB/groups/{$design->id}"), ['role' => 'admin'])->assertSessionHasNoErrors();
    expect(grpRole($this->web, $alice))->toBeNull();
});

test('agents never reach a group route', function () {
    $design = grpMake($this, 'design');
    $alice = grpPerson('alice');
    [, $token] = makeAgent($this->owner, AgentLevel::Delete);
    $before = [Group::all()->toArray(), DB::table('group_user')->get()->all(), DB::table('group_project')->get()->all()];

    foreach ([
        ['GET', '/settings/groups', []],
        ['POST', '/settings/groups', ['name' => 'Agents', 'handle' => 'agents']],
        ['PATCH', "/settings/groups/{$design->id}", ['name' => 'X', 'handle' => 'x-team']],
        ['DELETE', "/settings/groups/{$design->id}", []],
        ['POST', "/settings/groups/{$design->id}/members", ['emails' => [$alice->email]]],
        ['DELETE', "/settings/groups/{$design->id}/members/{$alice->id}", []],
        ['POST', '/projects/WEB/groups', ['group' => 'design', 'role' => 'admin']],
        ['PATCH', "/projects/WEB/groups/{$design->id}", ['role' => 'admin']],
        ['DELETE', "/projects/WEB/groups/{$design->id}", []],
    ] as [$method, $path, $data]) {
        asToken($token)->json($method, w($path), $data)->assertUnauthorized();
    }

    expect([Group::all()->toArray(), DB::table('group_user')->get()->all(), DB::table('group_project')->get()->all()])->toEqual($before);
});

test('group changes are audited, and the role changes they cause carry via_group', function () {
    $alice = grpPerson('alice');
    $design = grpMake($this, 'design', [$alice]);
    $person = ['project' => 'WEB', 'user_id' => $alice->id, 'email' => 'alice@example.com'];

    grpAttach($this, 'WEB', $design, 'member')->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->patch(w("/projects/WEB/groups/{$design->id}"), ['role' => 'admin'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->delete(w("/projects/WEB/groups/{$design->id}"))->assertSessionHasNoErrors();

    $row = fn (string $action) => AuditLog::where('action', $action)->sole();
    expect($row('project.group_added')->metadata)->toEqual(['group' => 'design', 'role' => 'member'])
        ->and($row('project.group_added')->target_label)->toBe('WEB')
        ->and($row('project.group_added')->actor_user_id)->toBe($this->owner->id)
        ->and($row('project.group_role_changed')->metadata)->toEqual(['group' => 'design', 'from' => 'member', 'to' => 'admin'])
        ->and($row('project.group_removed')->metadata)->toEqual(['group' => 'design', 'role' => 'admin'])
        ->and($row('project.member_added')->metadata)->toEqual([...$person, 'role' => 'member', 'billed_before' => false, 'billed_after' => true, 'via_group' => 'design'])
        ->and($row('project.member_added')->target_label)->toBe('alice@example.com')
        ->and($row('project.member_role_changed')->metadata)->toEqual([...$person, 'from' => 'member', 'to' => 'admin', 'billed_before' => true, 'billed_after' => true, 'via_group' => 'design'])
        ->and($row('project.member_removed')->metadata)->toEqual([...$person, 'role' => 'admin', 'billed_before' => true, 'billed_after' => false, 'via_group' => 'design']);
});

test('a group, its handle and its people never show across workspaces', function () {
    $alice = grpPerson('alice');
    $design = grpMake($this, 'design', [$alice]);
    $other = User::factory()->create(['email' => 'other@example.com']);
    $beta = makeWorkspace($other, 'beta');
    $stranger = User::factory()->create(['email' => 'stranger@example.com']);
    $beta->addMember($stranger, WorkspaceRole::Member);
    $betaGroup = app(GroupService::class)->create($beta, $other, ['name' => 'Beta secret', 'handle' => 'design']);
    app(GroupService::class)->addMembers($betaGroup, $other, [$stranger->email]);
    app(GroupService::class)->create($beta, $other, ['name' => 'Beta only', 'handle' => 'beta-only']);
    useWorkspace($this->ws, $this->owner);

    $this->actingAs($this->owner)->get(w('/settings/groups'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->has('groups', 1)->where('groups.0.id', $design->id)->where('groups.0.members.0.email', 'alice@example.com'));
    // Beta's people can't join Acme's group, and the refusal lists Acme's people only.
    $this->actingAs($this->owner)->post(w("/settings/groups/{$design->id}/members"), ['emails' => [$stranger->email]])->assertSessionHasErrors('emails');
    expect(session('errors')->first('emails'))->not->toContain('other@example.com');
    // Beta's group ids answer 404 in Acme.
    $this->actingAs($this->owner)->patch(w("/settings/groups/{$betaGroup->id}"), ['name' => 'X', 'handle' => 'x-team'])->assertNotFound();
    $this->actingAs($this->owner)->delete(w("/settings/groups/{$betaGroup->id}/members/{$stranger->id}"))->assertNotFound();
    // Beta's person in Acme's group: the same answer as anyone not in it, never their email.
    $this->actingAs($this->owner)->delete(w("/settings/groups/{$design->id}/members/{$stranger->id}"))
        ->assertSessionHasErrors(['member' => 'That person is not in @design. People in it: alice@example.com.']);
    $this->actingAs($this->owner)->delete(w("/projects/WEB/groups/{$betaGroup->id}"))->assertNotFound();
    // A handle means this workspace's group; Beta's own handles are unknown here.
    grpAttach($this, 'WEB', $design, 'member')->assertSessionHasNoErrors();
    expect(DB::table('group_project')->pluck('group_id')->all())->toBe([$design->id]);
    $this->actingAs($this->owner)->post(w('/projects/WEB/groups'), ['group' => 'beta-only', 'role' => 'member'])
        ->assertSessionHasErrors(['group' => 'No group @beta-only in Acme. Groups: @design.']);
    $this->actingAs($this->owner)->get(w('/projects/WEB/settings'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->has('groups', 1)->where('groups.0.id', $design->id)->has('workspaceGroups', 1));
    // A service call with a group of another workspace is a 404 too.
    expect(fn () => app(GroupService::class)->attach($this->web, $betaGroup, ProjectRole::Viewer, $this->owner))->toThrow(Exception::class, 'That group was not found.');
    expect(DB::table('group_project')->count())->toBe(1);
});

test('copying a project\'s setup copies no groups', function () {
    $alice = grpPerson('alice');
    $design = grpMake($this, 'design', [$alice]);
    grpAttach($this, 'WEB', $design, 'member')->assertSessionHasNoErrors();

    $copy = app(ProjectService::class)->create($this->owner, ['key' => 'NEW', 'name' => 'New', 'copy_from' => 'WEB']);

    expect(DB::table('group_project')->where('project_id', $copy->id)->count())->toBe(0)
        ->and($copy->members()->pluck('email')->all())->toBe(['olive@example.com']);
});

test('project settings list the project\'s groups and say who comes through one', function () {
    [$alice, $bob] = [grpPerson('alice'), grpPerson('bob')];
    app(MembershipService::class)->add($this->web, $bob, ProjectRole::Viewer);
    $design = grpMake($this, 'design', [$alice, $bob]);
    grpMake($this, 'qa');
    grpAttach($this, 'WEB', $design, 'member')->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->get(w('/projects/WEB/settings'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('groups', [['id' => $design->id, 'name' => 'Design', 'handle' => 'design', 'role' => 'member', 'members' => 2]])
        ->where('workspaceGroups', [['id' => $design->id, 'name' => 'Design', 'handle' => 'design'], ['id' => Group::where('handle', 'qa')->value('id'), 'name' => 'Qa', 'handle' => 'qa']])
        ->where("access.{$alice->id}", ['direct' => null, 'groups' => ['design']])
        ->where("access.{$bob->id}", ['direct' => 'viewer', 'groups' => ['design']])
        ->where("access.{$this->owner->id}", ['direct' => 'admin', 'groups' => []]));

    // A project Member sees the groups but not the picker.
    $this->actingAs($bob)->get(w('/projects/WEB/settings'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->has('groups', 1)->where('workspaceGroups', []));
});
