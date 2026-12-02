<?php

use App\Enums\AgentLevel;
use App\Enums\AgentStatus;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Exceptions\PlanLimitReached;
use App\Models\AuditLog;
use App\Models\InboxItem;
use App\Models\Mention;
use App\Models\SupportSession;
use App\Models\SystemEvent;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Services\BulkEditService;
use App\Services\CommentService;
use App\Services\Entitlements;
use App\Services\GroupService;
use App\Services\InvitationService;
use App\Services\IssueService;
use App\Services\LabelService;
use App\Services\MembershipService;
use App\Services\ProjectService;
use App\Services\SupportSessionService;
use App\Services\UndoService;
use App\Services\WorkspaceMemberService;
use App\Services\WorkspaceUsage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use JsonSchema\Validator;

// Spec 7.15 offboarding (5-D1, 5-D2, 5-R14..5-R16): deactivate signs a person out, revokes their agents and tokens,
// keeps their history and roles for Reactivate, and offers to reassign their open issues.

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Olive Owner', 'email' => 'olive@example.com']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->sam = addMember($this->web, User::factory()->create(['name' => 'Sam Smith', 'email' => 'sam@example.com']), ProjectRole::Member);
    $this->alex = addMember($this->web, User::factory()->create(['name' => 'Alex', 'email' => 'alex@example.com']), ProjectRole::Member);
    $this->issue = makeIssue($this->web, $this->sam, ['title' => 'Sam wrote this', 'assignee' => 'sam@example.com']);
    $this->members = app(WorkspaceMemberService::class);
});

function offDeactivate($t, User $member, array $data = [], ?User $as = null)
{
    test()->flushHeaders();
    app('auth')->forgetGuards();

    return $t->actingAs($as ?? $t->owner)->from(w('/settings/members'))->post(w("/settings/members/{$member->id}/deactivate"), $data);
}

function offReactivate($t, User $member, ?User $as = null)
{
    test()->flushHeaders();
    app('auth')->forgetGuards();

    return $t->actingAs($as ?? $t->owner)->from(w('/settings/members'))->post(w("/settings/members/{$member->id}/reactivate"));
}

function offMcpList(string $token)
{
    return asToken($token)->withHeader('Accept', 'application/json, text/event-stream')
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) []]);
}

function offPerson($t, string $name, WorkspaceRole $role = WorkspaceRole::Member): User
{
    $user = User::factory()->create(['name' => ucfirst($name), 'email' => "{$name}@example.com"]);
    $t->ws->addMember($user, $role);
    $user->forceFill(['current_workspace_id' => $t->ws->id])->save();

    return $user;
}

test('review focus 1: every way back in is refused after deactivation, and their history keeps their name', function () {
    useReverbForChannelAuth();
    $api = makeProject($this->owner, 'API');
    // A pending invitation for the same address (to another project).
    $invitation = app(InvitationService::class)->invite($this->ws, $this->owner, 'sam@example.com', WorkspaceRole::Member, $api, ProjectRole::Member);
    [$agent, $plain] = makeAgent($this->sam, AgentLevel::Write);
    $oauth = oauthConnect($this->sam, $agent->id);
    $support = app(SupportSessionService::class);
    $open = basename($support->start($this->ws, $this->sam, ['name' => 'Staff', 'email' => 'staff@example.com'], 'Ticket 1', 30));
    $support->consume($open);
    $unused = basename($support->start($this->ws, $this->sam, ['name' => 'Staff', 'email' => 'staff@example.com'], 'Ticket 2', 30));
    // An open browser tab (database sessions), and someone else's.
    DB::table('sessions')->insert([
        ['id' => 'sam-tab', 'user_id' => $this->sam->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()],
        ['id' => 'olive-tab', 'user_id' => $this->owner->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()],
    ]);
    $remember = fn () => test()->withCookie(Auth::guard('web')->getRecallerName(), "{$this->sam->id}|{$this->sam->remember_token}|{$this->sam->password}");
    $oldRemember = $this->sam->remember_token;
    $channel = "workspace.{$this->ws->id}.project.{$this->web->id}";
    $billed = app(WorkspaceUsage::class)->billedUsers($this->ws);

    // Each way in works first.
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $remember()->get('/profile')->assertOk();
    $this->defaultCookies = [];
    asToken($plain)->getJson('/api/v1/projects')->assertOk();
    offMcpList($oauth['access_token'])->assertOk();
    channelAuth($this->sam, $channel)->assertOk();

    offDeactivate($this, $this->sam)->assertSessionHasNoErrors()->assertRedirect();

    // Fix round 1: their seat frees although an invitation for them is still pending (it can't be accepted).
    expect(app(WorkspaceUsage::class)->billedUsers($this->ws))->toBe($billed - 1);
    expect(DB::table('sessions')->pluck('id')->all())->toBe(['olive-tab'])
        ->and($this->sam->fresh()->remember_token)->not->toBe($oldRemember);
    // The test's session store still holds the login the cookie made above: start from none, as a new visit would.
    $this->flushSession();
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->withCookie(Auth::guard('web')->getRecallerName(), "{$this->sam->id}|{$oldRemember}|{$this->sam->password}")->get('/profile')->assertRedirect('/login');
    $this->defaultCookies = [];
    // A session that somehow survives can't reach the workspace either.
    $this->actingAs($this->sam)->get(w('/dashboard'))->assertNotFound();
    asToken($plain)->getJson('/api/v1/projects')->assertUnauthorized();
    offMcpList($oauth['access_token'])->assertUnauthorized();
    channelAuth($this->sam, $channel)->assertForbidden();
    expect($agent->fresh()->status)->toBe(AgentStatus::Revoked)
        ->and(SupportSession::where('target_user_id', $this->sam->id)->whereNull('ended_at')->count())->toBe(0)
        ->and(AuditLog::where('action', 'staff.support_session_ended')->count())->toBe(2);
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->get("/support/{$unused}")->assertNotFound();

    $this->actingAs($this->sam)->post("/invitations/{$invitation->id}/accept")->assertSessionHasErrors('invitation');
    expect($api->members()->whereKey($this->sam->id)->exists())->toBeFalse()
        ->and(app(InvitationService::class)->refusal($invitation->fresh(), $this->sam))->toBe(InvitationService::DEACTIVATED);

    // History still names them.
    $this->flushHeaders();
    app('auth')->forgetGuards();
    apiAsPerson($this->owner);
    $this->getJson('/api/v1/issues/WEB-1')->assertOk()
        ->assertJsonPath('data.reporter.name', 'Sam Smith')->assertJsonPath('data.assignee.name', 'Sam Smith');
    $this->getJson('/api/v1/issues/WEB-1/activity')->assertOk()->assertSee('Sam Smith');
});

test('deactivated people are listed as Deactivated with their roles, and left out of pickers, @ and usage', function () {
    $billedBefore = app(WorkspaceUsage::class)->billedUsers($this->ws);
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();

    $members = collect($this->actingAs($this->owner)->get(w('/settings/members'))->assertOk()->viewData('page')['props']['members']);
    expect($members->firstWhere('email', 'sam@example.com'))->toMatchArray(['deactivated' => true, 'billed' => false, 'projects' => [['key' => 'WEB', 'role' => 'member']]])
        ->and($members->firstWhere('email', 'alex@example.com')['deactivated'])->toBeFalse()
        ->and(app(WorkspaceUsage::class)->billedUsers($this->ws))->toBe($billedBefore - 1)
        ->and(collect(app(ProjectService::class)->issueOptions($this->web)['members'])->pluck('email')->all())->not->toContain('sam@example.com');

    $this->actingAs($this->owner)->getJson(w('/projects/WEB/mentionable'))->assertOk()->assertDontSee('sam@example.com');

    $comment = app(CommentService::class)->add($this->issue, $this->owner, 'Ping @sam@example.com');
    expect(Mention::where('mentioned_user_id', $this->sam->id)->count())->toBe(0)
        ->and(InboxItem::where('user_id', $this->sam->id)->where('event', 'mention')->count())->toBe(0)
        ->and($comment->warnings[0]['code'])->toBe('mention_not_member');
});

test('an Admin cannot deactivate an Owner, nobody deactivates themselves, Members cannot deactivate, and a deactivated Owner is not counted as one', function () {
    $adam = offPerson($this, 'adam', WorkspaceRole::Admin);
    $otto = offPerson($this, 'otto', WorkspaceRole::Owner);

    offDeactivate($this, $this->owner, as: $adam)->assertSessionHasErrors(['member' => WorkspaceMemberService::OWNERS_ONLY]);
    offDeactivate($this, $this->owner)->assertSessionHasErrors(['member' => "You can't deactivate yourself. Ask another Owner or Admin."]);
    offDeactivate($this, $this->alex, as: $this->sam)->assertForbidden();
    expect($this->owner->workspaceRole($this->ws))->toBe(WorkspaceRole::Owner);

    offDeactivate($this, $otto)->assertSessionHasNoErrors();
    expect(fn () => $this->members->changeRole($this->ws, $this->owner, $this->owner, WorkspaceRole::Admin))
        ->toThrow(ValidationException::class, WorkspaceMemberService::LAST_OWNER);

    // Admins reactivate Members and Admins, never Owners.
    offReactivate($this, $otto, as: $adam)->assertSessionHasErrors(['member' => WorkspaceMemberService::OWNERS_ONLY]);
    // Reactivating someone who is active is a 404.
    offReactivate($this, $this->alex)->assertNotFound();
});

test('the only Admin of a project needs a new Admin picked first, who must be an active member', function () {
    $api = makeProject($this->owner, 'API');
    addMember($api, $this->sam, ProjectRole::Admin);
    // Olive leaves API's admin to Sam alone.
    DB::table('project_user')->where('project_id', $api->id)->where('user_id', $this->owner->id)->delete();
    $kim = offPerson($this, 'kim');
    offDeactivate($this, $kim)->assertSessionHasNoErrors();

    offDeactivate($this, $this->sam)->assertSessionHasErrors(['new_admins' => 'sam@example.com is the only admin of API. Pick a new admin for each first.']);
    offDeactivate($this, $this->sam, ['new_admins' => ['API' => 'kim@example.com']])->assertSessionHasErrors('new_admins.API');
    expect($this->sam->workspaceRole($this->ws))->toBe(WorkspaceRole::Member);

    offDeactivate($this, $this->sam, ['new_admins' => ['api' => 'alex@example.com']])->assertSessionHasNoErrors();
    expect($api->roleFor($this->alex))->toBe(ProjectRole::Admin)
        ->and($this->sam->workspaceRole($this->ws))->toBeNull()
        // Their own role stays for Reactivate.
        ->and(DB::table('project_user')->where('project_id', $api->id)->where('user_id', $this->sam->id)->value('role'))->toBe('admin');
});

test('a deactivated Admin of a project does not count as its Admin', function () {
    $api = makeProject($this->owner, 'API');
    addMember($api, $this->sam, ProjectRole::Admin);
    addMember($api, $this->alex, ProjectRole::Admin);
    DB::table('project_user')->where('project_id', $api->id)->where('user_id', $this->owner->id)->delete();
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();

    // Alex is now API's only active Admin.
    offDeactivate($this, $this->alex)->assertSessionHasErrors('new_admins');
    $this->actingAs($this->owner)->get(w('/settings/members'))->assertInertia(fn ($p) => $p->where("soleAdminOf.{$this->alex->id}", ['API'])->etc());
});

test('the seat frees at once and Reactivate needs one: a full workspace answers plan_limit', function () {
    $usage = app(WorkspaceUsage::class);
    app(Entitlements::class)->set($this->ws, Entitlement::BilledUsers, '3', 'override');
    expect($usage->billedUsers($this->ws))->toBe(3);

    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    expect($usage->billedUsers($this->ws))->toBe(2);
    addMember($this->web, offPerson($this, 'kim'), ProjectRole::Member);

    offReactivate($this, $this->sam)->assertSessionHasErrors('plan_limit');
    expect($this->sam->workspaceRole($this->ws))->toBeNull()
        ->and(AuditLog::where('action', 'plan_limit.reached')->count())->toBe(1);

    app(Entitlements::class)->set($this->ws, Entitlement::BilledUsers, '4', 'override');
    offReactivate($this, $this->sam)->assertSessionHasNoErrors();
    expect($this->sam->workspaceRole($this->ws))->toBe(WorkspaceRole::Member)
        ->and($usage->billedUsers($this->ws))->toBe(4);
});

test('a Viewer reactivated on a full Viewers limit is refused too', function () {
    $vic = offPerson($this, 'vic');
    app(Entitlements::class)->set($this->ws, Entitlement::Viewers, '1', 'override');
    offDeactivate($this, $vic)->assertSessionHasNoErrors();
    offPerson($this, 'val');

    expect(fn () => $this->members->reactivate($this->ws, $this->owner, $vic))->toThrow(PlanLimitReached::class);
});

test('deactivate sends member.removed and reactivate member.added, both with billed and valid against the contract', function () {
    config(['pm.system_events_url' => 'https://platform.example.test/events', 'pm.system_events_secret' => 'events-secret']);

    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    offReactivate($this, $this->sam)->assertSessionHasNoErrors();

    $removed = SystemEvent::where('type', 'member.removed')->sole();
    $added = SystemEvent::where('type', 'member.added')->sole();
    expect($removed->payload)->toMatchArray(['role' => 'member', 'billed' => true])
        ->and($removed->payload['user'])->toEqual(['id' => $this->sam->id, 'email' => 'sam@example.com', 'name' => 'Sam Smith'])
        ->and($added->payload)->toMatchArray(['role' => 'member', 'billed' => true])
        ->and($removed->payload['usage']['billed_users'])->toBe($added->payload['usage']['billed_users'] - 1);
    foreach ([$removed, $added] as $event) {
        $validator = new Validator;
        $payload = json_decode(json_encode($event->payload));
        $validator->validate($payload, (object) ['$ref' => 'file://'.base_path('docs/contract/events/member.json')]);
        expect($validator->getErrors())->toBe([]);
    }
});

test('audit rows: member.deactivated and member.reactivated, and their agents are revoked as owner_deactivated and stay revoked', function () {
    [$agent] = makeAgent($this->sam, AgentLevel::Write);
    AuditLog::query()->toBase()->delete();

    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    offReactivate($this, $this->sam)->assertSessionHasNoErrors();

    $rows = AuditLog::whereIn('action', ['member.deactivated', 'member.reactivated'])->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe(['member.deactivated', 'member.reactivated'])
        ->and($rows->pluck('actor_user_id')->unique()->all())->toBe([$this->owner->id])
        ->and($rows->pluck('target_label')->unique()->all())->toBe(['sam@example.com'])
        ->and($rows[0]->metadata)->toEqual(['role' => 'member', 'billed' => true])
        ->and($rows[1]->metadata)->toEqual(['role' => 'member', 'billed' => true])
        ->and(AuditLog::where('action', 'agent.revoked')->sole()->metadata)->toEqual(['by' => 'system', 'reason' => 'owner_deactivated'])
        ->and($agent->fresh()->status)->toBe(AgentStatus::Revoked);
});

test('groups drop their roles while someone is deactivated and Reactivate brings them back', function () {
    $api = makeProject($this->owner, 'API');
    $groups = app(GroupService::class);
    $qa = $groups->create($this->ws, $this->owner, ['name' => 'QA', 'handle' => 'qa']);
    $groups->addMembers($qa, $this->owner, ['sam@example.com']);
    $groups->attach($api, $qa, ProjectRole::Admin, $this->owner);
    expect($api->roleFor($this->sam))->toBe(ProjectRole::Admin);

    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    expect(DB::table('project_user')->where('project_id', $api->id)->where('user_id', $this->sam->id)->exists())->toBeFalse()
        ->and($this->web->roleFor($this->sam))->toBe(ProjectRole::Member)
        ->and($qa->members()->whereKey($this->sam->id)->exists())->toBeTrue();

    // A group change meanwhile leaves them out too.
    $groups->changeRole($api, $qa, ProjectRole::Member, $this->owner);
    expect(DB::table('project_user')->where('project_id', $api->id)->where('user_id', $this->sam->id)->exists())->toBeFalse();

    offReactivate($this, $this->sam)->assertSessionHasNoErrors();
    expect($api->roleFor($this->sam))->toBe(ProjectRole::Member)->and($this->web->roleFor($this->sam))->toBe(ProjectRole::Member);
});

test('reassign moves only open issues in projects the Admin can edit, lists the rest, and one Undo puts them back', function () {
    makeIssue($this->web, $this->owner, ['title' => 'Done one', 'assignee' => 'sam@example.com', 'status' => 'Done']);
    $ops = makeProject($this->alex, 'OPS');
    addMember($ops, $this->sam, ProjectRole::Member);
    makeIssue($ops, $this->alex, ['title' => 'Elsewhere', 'assignee' => 'sam@example.com']);
    useWorkspace($this->ws);
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();

    $members = collect($this->actingAs($this->owner)->get(w('/settings/members'))->viewData('page')['props']['members']);
    expect($members->firstWhere('email', 'sam@example.com')['open_issues'])->toBe(1);

    $this->actingAs($this->owner)->from(w('/settings/members'))->post(w("/settings/members/{$this->sam->id}/reassign/preview"), ['to' => 'alex@example.com'])
        ->assertSessionHasNoErrors();
    $preview = session('bulk.preview');
    expect($preview['items'])->toBe([['key' => 'WEB-1', 'version' => $this->issue->fresh()->version]])
        ->and($preview['skipped'])->toBe([['key' => 'OPS-1', 'reason' => "You can't edit OPS-1."]]);

    // Keys the preview didn't offer are dropped.
    $this->actingAs($this->owner)->from(w('/settings/members'))->post(w("/settings/members/{$this->sam->id}/reassign"), [
        'to' => 'alex@example.com', 'items' => [...$preview['items'], ['key' => 'WEB-2', 'version' => 1]],
    ])->assertSessionHasNoErrors()->assertSessionHas('bulk.result.applied', ['WEB-1']);
    $token = session('undo.data.token');
    expect($this->issue->fresh()->assignee_id)->toBe($this->alex->id)
        ->and(DB::table('issues')->where('title', 'Done one')->value('assignee_id'))->toBe($this->sam->id)
        ->and(DB::table('issues')->where('title', 'Elsewhere')->value('assignee_id'))->toBe($this->sam->id)
        ->and(AuditLog::where('action', 'issues.reassigned')->sole()->metadata)->toEqual(['count' => 1, 'from' => 'sam@example.com', 'to' => 'alex@example.com']);

    $this->actingAs($this->owner)->from(w('/settings/members'))->post(w('/bulk-edit/undo'), ['token' => $token])->assertSessionHasNoErrors();
    expect($this->issue->fresh()->assignee_id)->toBe($this->sam->id);
});

test('reassign is for deactivated people, to an active member, by Owners and Admins only', function () {
    $this->actingAs($this->owner)->post(w("/settings/members/{$this->alex->id}/reassign/preview"), ['to' => 'olive@example.com'])->assertNotFound();
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    $kim = offPerson($this, 'kim');
    offDeactivate($this, $kim)->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->from(w('/settings/members'))->post(w("/settings/members/{$this->sam->id}/reassign/preview"), ['to' => 'kim@example.com'])
        ->assertSessionHasErrors('to');
    $this->actingAs($this->alex)->post(w("/settings/members/{$this->sam->id}/reassign/preview"), ['to' => 'alex@example.com'])->assertForbidden();
});

test('an invitation to a deactivated person is refused, naming Reactivate', function () {
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->from(w('/settings/members'))->post(w('/settings/members/invitations'), ['email' => 'SAM@example.com', 'role' => 'member'])
        ->assertSessionHasErrors(['email' => 'sam@example.com is already a deactivated member of Acme. Reactivate them in Members instead.']);
    expect(WorkspaceInvitation::count())->toBe(0);
});

test('someone deactivated in one workspace keeps their other workspaces', function () {
    $beta = makeWorkspace($this->owner, 'beta');
    $beta->addMember($this->sam, WorkspaceRole::Member);
    useWorkspace($this->ws);
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();

    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->actingAs($this->sam->fresh())->get('/beta/dashboard')->assertOk();
    expect($this->sam->workspaces()->pluck('slug')->all())->toBe(['beta']);
});

test('task 4 carry-over: a deactivated member of @qa is not told, gets no row, is not counted, and Reactivate makes them mentionable again', function () {
    $groups = app(GroupService::class);
    $qa = $groups->create($this->ws, $this->owner, ['name' => 'QA', 'handle' => 'qa']);
    $pat = offPerson($this, 'pat');
    $groups->addMembers($qa, $this->owner, ['sam@example.com', 'alex@example.com', 'pat@example.com']);
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    offDeactivate($this, $pat)->assertSessionHasNoErrors();
    InboxItem::query()->delete();

    expect(collect(app(ProjectService::class)->issueOptions($this->web)['groups'])->firstWhere('handle', 'qa')['people'])->toBe(1);
    $comment = app(CommentService::class)->add($this->issue, $this->owner, 'Ready for @qa');
    expect(Mention::where('mentioned_user_id', $this->sam->id)->count())->toBe(0)
        ->and(InboxItem::where('user_id', $this->sam->id)->where('event', 'mention')->count())->toBe(0)
        ->and(InboxItem::where('user_id', $this->alex->id)->where('event', 'mention')->count())->toBe(1)
        // Pat can't see WEB, but is deactivated: not counted.
        ->and($comment->warnings)->toBe([]);

    offReactivate($this, $this->sam)->assertSessionHasNoErrors();
    expect(collect(app(ProjectService::class)->issueOptions($this->web)['groups'])->firstWhere('handle', 'qa')['people'])->toBe(2);
    app(CommentService::class)->add($this->issue, $this->owner, 'Again @qa');
    expect(Mention::where('mentioned_user_id', $this->sam->id)->count())->toBe(1)
        ->and(InboxItem::where('user_id', $this->sam->id)->where('event', 'mention')->count())->toBe(1);
});

test('fix 1: a deactivated Admin keeps no project managed: the last active Admin cannot leave, be demoted or lose Admin through a group', function () {
    $api = makeProject($this->owner, 'API');
    $ops = makeProject($this->owner, 'OPS');
    addMember($api, $this->sam, ProjectRole::Admin);
    addMember($api, $this->alex, ProjectRole::Admin);
    addMember($ops, $this->sam, ProjectRole::Admin);
    $groups = app(GroupService::class);
    $leads = $groups->create($this->ws, $this->owner, ['name' => 'Leads', 'handle' => 'leads']);
    $groups->addMembers($leads, $this->owner, ['alex@example.com']);
    $groups->attach($ops, $leads, ProjectRole::Admin, $this->owner);
    DB::table('project_user')->whereIn('project_id', [$api->id, $ops->id])->where('user_id', $this->owner->id)->delete();
    $this->members->deactivate($this->ws, $this->owner, $this->sam);
    $memberships = app(MembershipService::class);

    expect(fn () => $memberships->remove($api, $this->alex))->toThrow(ValidationException::class, sprintf(GroupService::NO_ADMIN, 'API'))
        ->and(fn () => $memberships->changeRole($api, $this->alex, ProjectRole::Member))->toThrow(ValidationException::class, sprintf(GroupService::NO_ADMIN, 'API'))
        ->and(fn () => $groups->removeMember($leads, $this->owner, $this->alex))->toThrow(ValidationException::class, sprintf(GroupService::NO_ADMIN, 'OPS'));
    expect($api->roleFor($this->alex))->toBe(ProjectRole::Admin)->and($ops->roleFor($this->alex))->toBe(ProjectRole::Admin);
});

test('fix 3: a deactivated person can be removed, with no seat needed on a full workspace', function () {
    $groups = app(GroupService::class);
    $qa = $groups->create($this->ws, $this->owner, ['name' => 'QA', 'handle' => 'qa']);
    $groups->addMembers($qa, $this->owner, ['sam@example.com']);
    app(Entitlements::class)->set($this->ws, Entitlement::BilledUsers, '3', 'override');
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    addMember($this->web, offPerson($this, 'kim'), ProjectRole::Member);
    AuditLog::query()->toBase()->delete();

    $this->actingAs($this->owner)->from(w('/settings/members'))->delete(w("/settings/members/{$this->sam->id}"))->assertSessionHasNoErrors();

    expect(DB::table('workspace_user')->where('user_id', $this->sam->id)->exists())->toBeFalse()
        ->and(DB::table('project_user')->where('user_id', $this->sam->id)->exists())->toBeFalse()
        ->and(DB::table('group_user')->where('user_id', $this->sam->id)->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'member.removed')->sole()->metadata)->toEqual(['role' => 'member', 'billed' => false])
        ->and(AuditLog::where('action', 'plan_limit.reached')->count())->toBe(0);
    // The address can be invited again.
    $this->actingAs($this->owner)->from(w('/settings/members'))->post(w('/settings/members/invitations'), ['email' => 'sam@example.com', 'role' => 'member'])
        ->assertSessionHasNoErrors();
});

test('fix 4: new work is not assigned to a deactivated person on REST, MCP and bulk; the current assignee re-sent and Undo still work', function () {
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    $refused = 'sam@example.com is deactivated in Acme. Assign one of: alex@example.com, olive@example.com.';
    [, $token] = makeAgent($this->owner, AgentLevel::Write);

    asToken($token)->postJson('/api/v1/projects/WEB/issues', ['title' => 'New', 'assignee' => 'sam@example.com'])
        ->assertUnprocessable()->assertJsonPath('errors.assignee.0', $refused);
    $mcp = asToken($token, ['Accept' => 'application/json, text/event-stream'])->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'create_issue', 'arguments' => ['project' => 'WEB', 'title' => 'New', 'assignee' => 'sam@example.com']]])->assertOk()->json('result');
    expect($mcp['isError'])->toBeTrue()->and(json_encode($mcp))->toContain('is deactivated in Acme');

    // WEB-1 is Sam's: sending it back unchanged with another edit works.
    asToken($token)->patchJson('/api/v1/issues/WEB-1', ['title' => 'Renamed', 'assignee' => 'sam@example.com', 'version' => $this->issue->fresh()->version])->assertOk();

    $other = makeIssue($this->web, $this->owner, ['title' => 'Unassigned']);
    $preview = app(BulkEditService::class)->preview($this->owner, ['keys' => [$other->key]], ['assignee' => 'sam@example.com']);
    expect($preview['items'])->toBe([])->and($preview['skipped'][0]['reason'])->toBe('sam@example.com is deactivated in Acme.');

    // Undo (web only) puts them back after a reassignment.
    $issues = app(IssueService::class);
    $issue = $issues->update($this->issue->fresh(), $this->owner, ['assignee' => 'alex@example.com']);
    expect(fn () => $issues->update($issue->fresh(), $this->owner, ['assignee' => 'sam@example.com']))->toThrow(ValidationException::class, $refused);
    $issues->update($issue->fresh(), $this->owner, ['assignee' => 'sam@example.com', 'version' => $issue->fresh()->version], 'undid');
    expect($this->issue->fresh()->assignee_id)->toBe($this->sam->id);
});

test('fix 5: the no-access page tells a deactivated person an admin can reactivate them', function () {
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();

    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->actingAs($this->sam->fresh())->get('/workspaces/no-access')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('message', 'Your access to Acme was deactivated. Ask an Owner or Admin to reactivate you.')->etc());
});

test('fix round 2: an Undo cannot assign a deactivated person who was not the assignee before the change undone', function () {
    $other = makeIssue($this->web, $this->owner, ['title' => 'Alex has it', 'assignee' => 'alex@example.com']);
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    $version = $other->fresh()->version;

    // On the web: a PATCH dressed as an Undo (no toast signature) is refused, nothing saved.
    $this->actingAs($this->owner)->from(w('/issues/'.$other->key))
        ->patch(w('/issues/'.$other->key), ['assignee' => 'sam@example.com', 'version' => $version, 'undo_of' => $version])
        ->assertSessionHasErrors(['undo' => 'This undo is no longer valid. Make the change again.']);
    expect($other->fresh()->assignee_id)->toBe($this->alex->id);

    // The history rule behind the signed web Undo (fix round 3): defence in depth at the service.
    expect(fn () => app(IssueService::class)->update($other->fresh(), $this->owner, ['assignee' => 'sam@example.com', 'version' => $version], 'undid'))
        ->toThrow(ValidationException::class, 'sam@example.com is deactivated in Acme. Assign one of: alex@example.com, olive@example.com.');
    expect($other->fresh()->assignee_id)->toBe($this->alex->id)->and($other->fresh()->version)->toBe($version);

    // The real Undo of moving Sam's issue to Alex still puts Sam back.
    $this->actingAs($this->owner)->from(w('/issues/WEB-1'))->patch(w('/issues/WEB-1'), ['assignee' => 'alex@example.com', 'version' => $this->issue->fresh()->version])->assertSessionHasNoErrors();
    $undo = session('undo');
    $this->actingAs($this->owner)->from(w('/issues/WEB-1'))->patch($undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect($this->issue->fresh()->assignee_id)->toBe($this->sam->id);
});

test('fix round 2: Members counts open issues for every deactivated person without a query per person', function () {
    makeIssue($this->web, $this->owner, ['title' => 'Alex has it', 'assignee' => 'alex@example.com']);
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    $queries = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $members = collect($this->actingAs($this->owner)->get(w('/settings/members'))->assertOk()->viewData('page')['props']['members']);
        DB::disableQueryLog();

        return [count(DB::getQueryLog()), $members];
    };
    [$one] = $queries();
    offDeactivate($this, $this->alex)->assertSessionHasNoErrors();
    offDeactivate($this, offPerson($this, 'kim'))->assertSessionHasNoErrors();
    [$three, $members] = $queries();

    expect($three)->toBe($one)
        ->and($members->pluck('open_issues', 'email')->all())->toEqual(['alex@example.com' => 1, 'kim@example.com' => 0, 'olive@example.com' => null, 'sam@example.com' => 1]);
});

test('fix round 3: a hand-made or another person\'s Undo marker is refused; the Undo from the toast restores a deactivated assignee', function () {
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    $patch = fn (array $data) => $this->actingAs($this->owner)->from(w('/issues/WEB-1'))->patch(w('/issues/WEB-1'), $data);
    $patch(['assignee' => 'alex@example.com', 'version' => $this->issue->fresh()->version])->assertSessionHasNoErrors();
    $undo = session('undo');
    $version = $this->issue->fresh()->version;
    $activities = DB::table('activities')->count();
    $refused = ['undo' => 'This undo is no longer valid. Make the change again.'];

    // Forged: the current version as undo_of (any editor can read it), with no signature.
    $patch(['assignee' => 'sam@example.com', 'version' => $version, 'undo_of' => $version])->assertSessionHasErrors($refused);
    // A signature made for someone else.
    $data = collect($undo['data'])->except(['version', 'undo_of', 'undo_sig'])->all();
    $patch([...$undo['data'], 'undo_sig' => app(UndoService::class)->signature($this->issue->fresh(), $this->alex, $data)])->assertSessionHasErrors($refused);
    expect($this->issue->fresh()->assignee_id)->toBe($this->alex->id)->and($this->issue->fresh()->version)->toBe($version)
        ->and(DB::table('activities')->count())->toBe($activities);

    // The toast's own data puts Sam back.
    $this->actingAs($this->owner)->from(w('/issues/WEB-1'))->patch($undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect($this->issue->fresh()->assignee_id)->toBe($this->sam->id);
});

/** Sends $data back to the web route as the Toaster does: a JSON body (nulls, empty arrays and ints survive as JSON). */
function offSendBack($t, string $url, array $data, string $from = '/issues/WEB-1')
{
    return $t->actingAs($t->owner)->from(w($from))->call('PATCH', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html'], json_encode($data));
}

function offEdit($t, array $data)
{
    $t->actingAs($t->owner)->from(w('/issues/WEB-1'))->patch(w('/issues/WEB-1'), [...$data, 'version' => $t->issue->fresh()->version])->assertSessionHasNoErrors();

    return session('undo');
}

test('fix round 4: a title edit\'s Undo signature cannot carry other data (a deactivated assignee, other labels or description)', function () {
    app(LabelService::class)->create($this->web, ['name' => 'bug']);
    offEdit($this, ['assignee' => 'alex@example.com']);
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();
    $title = offEdit($this, ['title' => 'Renamed']);
    $version = $this->issue->fresh()->version;
    $activities = DB::table('activities')->count();
    $refused = ['undo' => 'This undo is no longer valid. Make the change again.'];

    // Sam was the assignee this issue's last assignee change replaced: only the signature stands in the way.
    offSendBack($this, $title['url'], [...$title['data'], 'assignee' => 'sam@example.com'])->assertSessionHasErrors($refused);
    offSendBack($this, $title['url'], ['assignee' => 'sam@example.com', 'version' => $version, 'undo_of' => $version, 'undo_sig' => $title['data']['undo_sig']])->assertSessionHasErrors($refused);
    offSendBack($this, $title['url'], [...$title['data'], 'title' => 'Something else'])->assertSessionHasErrors($refused);
    offSendBack($this, $title['url'], [...$title['data'], 'description' => 'Injected'])->assertSessionHasErrors($refused);
    offSendBack($this, $title['url'], [...$title['data'], 'labels' => ['bug']])->assertSessionHasErrors($refused);
    expect($this->issue->fresh()->only(['assignee_id', 'title', 'version']))->toBe(['assignee_id' => $this->alex->id, 'title' => 'Renamed', 'version' => $version])
        ->and(DB::table('activities')->count())->toBe($activities);

    // Sent back exactly, it works.
    offSendBack($this, $title['url'], $title['data'])->assertSessionHasNoErrors();
    expect($this->issue->fresh()->title)->toBe('Sam wrote this');
});

test('fix round 4: the toast\'s Undo, sent back as JSON, still restores an assignee, status and resolution, labels and a null field', function () {
    app(LabelService::class)->create($this->web, ['name' => 'bug']);
    app(LabelService::class)->create($this->web, ['name' => 'ui']);
    offDeactivate($this, $this->sam)->assertSessionHasNoErrors();

    $undo = offEdit($this, ['assignee' => 'alex@example.com']);
    offSendBack($this, $undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect($this->issue->fresh()->assignee_id)->toBe($this->sam->id);

    $undo = offEdit($this, ['status' => 'Done']);
    expect($undo['data'])->toHaveKey('resolution');
    offSendBack($this, $undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect($this->issue->fresh()->load('status')->status->name)->toBe('To Do')->and($this->issue->fresh()->resolution)->toBeNull();

    offEdit($this, ['labels' => ['ui', 'bug']]);
    $undo = offEdit($this, ['labels' => []]);
    offSendBack($this, $undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect($this->issue->fresh()->labels()->pluck('name')->sort()->values()->all())->toBe(['bug', 'ui']);

    $undo = offEdit($this, ['due_date' => '2027-01-15', 'story_points' => 3]);
    expect($undo['data'])->toMatchArray(['due_date' => null, 'story_points' => null]);
    offSendBack($this, $undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect($this->issue->fresh()->due_date)->toBeNull()->and($this->issue->fresh()->story_points)->toBeNull();
});
