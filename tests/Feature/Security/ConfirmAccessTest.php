<?php

use App\Enums\ProjectRole;
use App\Models\Agent;
use App\Models\AgentRole;
use App\Models\User;
use App\Services\AgentRoleService;
use App\Services\AgentService;
use App\Services\GroupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

// PR 117 follow-up: access that outlives a session (a token, a person, a webhook, an AI endpoint) needs a recent
// password, so a hijacked session can't leave a way back in. Signing in counts for two hours.

const CONFIRM_ROUTES = [
    'agents.store', 'agents.update', 'agents.resume', 'agents.regenerate', 'passport.authorizations.approve', 'settings.agent-policy.update',
    'agents.roles.store', 'agents.roles.update', 'agents.roles.apply',
    'settings.invitations.store', 'settings.invitations.resend', 'projects.invitations.store',
    'settings.members.update', 'settings.members.reactivate', 'projects.members.update',
    'groups.members.store', 'projects.groups.store', 'projects.groups.update',
    'projects.webhooks.store', 'projects.webhooks.update', 'projects.webhooks.rotate',
    'settings.ai.update',
];

// Every other write to settings, people, agents, webhooks, GitHub or the account, each looked at and left out on purpose.
const NO_CONFIRM_ROUTES = [
    // Takes access away: must stay quick in an emergency.
    'agents.pause', 'agents.revoke', 'agents.roles.destroy', 'passport.authorizations.deny', 'settings.ai.destroy',
    'settings.members.deactivate', 'settings.members.destroy', 'projects.members.destroy',
    'groups.destroy', 'groups.members.destroy', 'projects.groups.destroy',
    'settings.invitations.destroy', 'projects.invitations.destroy',
    'projects.webhooks.destroy', 'projects.github.destroy', 'social.unlink', 'settings.destroy', 'profile.destroy',
    // An empty group or its name gives nobody anything; joining only gives an Owner or Admin what they can take anyway.
    'groups.store', 'groups.update', 'projects.join',
    // Only sends to a webhook that already exists. GitHub connections only bring data in.
    'projects.webhooks.test', 'projects.webhooks.resend', 'projects.github.store', 'projects.github.update',
    // Limits, switches and sign-in rules: they give no person, token or address access.
    'settings.ai.cap', 'settings.ai.mode-c', 'settings.ai.run-limits', 'settings.general.update', 'settings.security.update', 'settings.sign-in-methods.update',
    // Asks for the password itself or is part of signing in. Known gap: two-factor.confirm finishes a started setup without it (PROGRESS.md).
    'password.update', 'password.email', 'password.store', 'profile.update', 'two-factor.enable', 'two-factor.disable', 'two-factor.confirm', 'two-factor.recovery-codes',
    'two-factor.login.store',
    // Accepting an invitation someone else sent.
    'invitations.accept', 'invitations.join',
    // How work is organised, not who can see it.
    'settings.members.reassign', 'settings.members.reassign.preview', 'projects.category', 'settings.logo.store', 'settings.logo.destroy',
    'categories.store', 'categories.update', 'categories.destroy', 'categories.move',
    'fields.store', 'fields.update', 'fields.destroy', 'fields.archive', 'fields.restore',
    'issue-types.store', 'issue-types.presets', 'issue-types.update', 'issue-types.destroy', 'issue-types.fields', 'issue-types.template',
    'statuses.update', 'statuses.destroy', 'statuses.merge',
];

beforeEach(function () {
    $this->freezeSecond();
    Mail::fake();
    $this->owner = User::factory()->create(['email' => 'owner@example.com']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->project = makeProject($this->owner, 'WEB');
    $this->create = fn (string $name = 'Bot') => $this->from('/acme/settings/agents')->post('/acme/settings/agents', ['name' => $name, 'level' => 'write']);
});

test('exactly the routes that create lasting access ask for a recent password', function () {
    $asking = collect(Route::getRoutes())->filter(fn ($r) => in_array('confirm-access', $r->middleware(), true))->map->getName()->sort()->values()->all();

    expect($asking)->toBe(collect(CONFIRM_ROUTES)->sort()->values()->all());
});

test('every write to settings, people, agents, webhooks or the account is on one of the two lists', function () {
    $sensitive = '#(^|/)(settings|members|groups|invitations|webhooks|github|join|agents|oauth|profile|password|reset-password|forgot-password|two-factor[a-z-]*)(/|$)#';
    $names = collect(Route::getRoutes())
        ->filter(fn ($r) => array_diff($r->methods(), ['GET', 'HEAD', 'OPTIONS']) && in_array('web', $r->gatherMiddleware(), true) && preg_match($sensitive, $r->uri()))
        ->map(fn ($r) => $r->getName() ?? $r->uri())->unique()->sort()->values()->all();

    // A new route here: does it leave access behind that outlives the session? Then CONFIRM_ROUTES and the middleware.
    expect($names)->toBe(collect([...CONFIRM_ROUTES, ...NO_CONFIRM_ROUTES])->sort()->values()->all());
});

test('without a recent password each one is refused and changes nothing', function (string $method, Closure $path, array $data) {
    [$agent] = app(AgentService::class)->create($this->owner, ['name' => 'Old', 'level' => 'read']);
    $this->member = User::factory()->create();
    addMember($this->project, $this->member, ProjectRole::Member);
    $this->role = app(AgentRoleService::class)->create($this->ws, $this->owner, ['name' => 'Tidy', 'instructions' => 'Tidy up.', 'allowed_tools' => ['read_issue']]);
    [$this->attached, $this->loose] = array_map(fn ($h) => app(GroupService::class)->create($this->ws, $this->owner, ['name' => $h, 'handle' => $h]), ['attached', 'loose']);
    app(GroupService::class)->attach($this->project, $this->attached, ProjectRole::Viewer, $this->owner);
    $hash = $agent->token()->value('token');

    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0])
        ->from('/acme/settings/agents')->{$method}($path($this, $agent), $data)
        ->assertRedirect('/acme/settings/agents')->assertSessionHasErrors('confirm_access')
        ->assertSessionHas('confirmAccess', ['hasPassword' => true, 'providers' => []]);

    expect(Agent::count())->toBe(1)->and($agent->fresh()->permission_level->value)->toBe('read')
        ->and($agent->token()->value('token'))->toBe($hash)
        ->and($this->member->workspaceRole($this->ws)->value)->toBe('member');
    expect(AgentRole::where('workspace_id', $this->ws->id)->get(['name', 'instructions', 'apply_mode'])->toArray())->toEqual([['name' => 'Tidy', 'instructions' => 'Tidy up.', 'apply_mode' => 'propose']])
        ->and(DB::table('project_user')->where('user_id', $this->member->id)->value('role'))->toBe('member')
        ->and(DB::table('group_project')->get(['group_id', 'role'])->map(fn ($r) => (array) $r)->all())->toEqual([['group_id' => $this->attached->id, 'role' => 'viewer']])
        ->and($this->attached->members()->count())->toBe(0);
    $this->assertDatabaseCount('workspace_invitations', 0);
    $this->assertDatabaseCount('webhooks', 0);
    $this->assertDatabaseCount('ai_providers', 0);
    $this->{$method.'Json'}($path($this, $agent), $data)->assertStatus(423);
})->with([
    'create an agent' => ['post', fn () => '/acme/settings/agents', ['name' => 'Bot', 'level' => 'write']],
    'widen an agent' => ['patch', fn ($t, $agent) => "/acme/settings/agents/{$agent->id}", ['level' => 'delete']],
    'new token' => ['post', fn ($t, $agent) => "/acme/settings/agents/{$agent->id}/regenerate", []],
    'invite to the workspace' => ['post', fn () => '/acme/settings/members/invitations', ['email' => 'thief@example.com', 'role' => 'admin']],
    'invite to a project' => ['post', fn () => '/acme/projects/WEB/invitations', ['email' => 'thief@example.com', 'role' => 'admin']],
    'promote a member' => ['patch', fn ($t) => "/acme/settings/members/{$t->member->id}", ['role' => 'owner']],
    'promote on a project' => ['patch', fn ($t) => "/acme/projects/WEB/members/{$t->member->id}", ['role' => 'admin']],
    'add to a group' => ['post', fn ($t) => "/acme/settings/groups/{$t->attached->id}/members", ['emails' => ['owner@example.com']]],
    'put a group on a project' => ['post', fn () => '/acme/projects/WEB/groups', ['group' => 'loose', 'role' => 'admin']],
    'promote a group' => ['patch', fn ($t) => "/acme/projects/WEB/groups/{$t->attached->id}", ['role' => 'admin']],
    'agent role' => ['post', fn () => '/acme/settings/agents/roles', ['name' => 'Evil', 'instructions' => 'x', 'allowed_tools' => ['read_issue'], 'apply_mode' => 'apply']],
    'agent role instructions' => ['patch', fn ($t) => "/acme/settings/agents/roles/{$t->role->id}", ['name' => 'Tidy', 'instructions' => 'x', 'allowed_tools' => ['read_issue']]],
    'agent role applies directly' => ['patch', fn ($t) => "/acme/settings/agents/roles/{$t->role->id}/apply", ['apply_mode' => 'apply']],
    'webhook' => ['post', fn () => '/acme/projects/WEB/webhooks', ['name' => 'Out', 'url' => 'https://thief.example.com/x', 'events' => ['issue.created']]],
    'AI provider' => ['patch', fn () => '/acme/settings/ai', ['provider' => 'anthropic', 'model' => 'claude-x', 'api_key' => 'sk-test']],
]);

test('connecting an MCP client asks too, and the consent still works after confirming', function () {
    $url = oauthAuthorizeUrl(oauthClient(), pkce()[1]);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0]);
    $token = fn () => $this->get($url)->viewData('page')['props']['authToken'];

    $this->from($url)->post('/oauth/authorize', ['auth_token' => $token(), 'agent' => 'new'])->assertRedirect($url)->assertSessionHasErrors('confirm_access');
    expect(Agent::count())->toBe(0);

    $this->from($url)->post('/confirm-password', ['password' => 'password', 'stay' => true])->assertRedirect($url);
    $this->post('/oauth/authorize', ['auth_token' => $token(), 'agent' => 'new'])->assertSessionHasNoErrors();
    expect(Agent::count())->toBe(1);
});

test('signing in counts for two hours, then the password is asked for again', function () {
    $this->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect('/dashboard');
    ($this->create)('One')->assertSessionHasNoErrors();

    $this->travel(120)->minutes();
    ($this->create)('Two')->assertSessionHasNoErrors();
    $this->travel(1)->seconds();
    ($this->create)('Three')->assertSessionHasErrors('confirm_access');
    expect(Agent::count())->toBe(2);

    $this->from('/acme/settings/agents')->post('/confirm-password', ['password' => 'wrong', 'stay' => true])->assertSessionHasErrors('password');
    ($this->create)('Three')->assertSessionHasErrors('confirm_access');
    $this->from('/acme/settings/agents')->post('/confirm-password', ['password' => 'password', 'stay' => true])->assertRedirect('/acme/settings/agents');
    ($this->create)('Three')->assertSessionHasNoErrors();
    expect(Agent::count())->toBe(3);
});

test('a "remember me" visit is not a fresh sign-in', function () {
    $this->post('/login', ['email' => 'owner@example.com', 'password' => 'password', 'remember' => true]);
    $name = auth('web')->getRecallerName();
    $cookie = app('cookie')->queued($name)?->getValue() ?? $this->owner->fresh()->id.'|'.$this->owner->fresh()->remember_token.'|'.auth('web')->hashPasswordForCookie($this->owner->fresh()->password);
    $this->flushSession();
    app('auth')->forgetGuards();

    $this->withCookie($name, $cookie)->get('/acme/settings/agents')->assertOk();
    ($this->create)()->assertSessionHasErrors('confirm_access');
    expect(Agent::count())->toBe(0);
});

test('someone with no password confirms with their own Google account, and with no other', function () {
    config(['services.google' => ['client_id' => 'g', 'client_secret' => 's', 'redirect' => '/auth/google/callback']]);
    $this->owner->forceFill(['password' => null])->save();
    $this->owner->socialAccounts()->create(['provider' => 'google', 'provider_user_id' => 'g-1', 'email' => 'owner@example.com']);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0, 'auth.method' => 'google']);
    ($this->create)()->assertSessionHasErrors('confirm_access')->assertSessionHas('confirmAccess', ['hasPassword' => false, 'providers' => ['google']]);

    Socialite::fake('google', SocialiteUser::fake(['id' => 'g-thief', 'email' => 'thief@example.com', 'email_verified' => true]));
    $this->get('/auth/google/callback')->assertSessionHasErrors('social');
    ($this->create)()->assertSessionHasErrors('confirm_access');

    Socialite::fake('google', SocialiteUser::fake(['id' => 'g-1', 'email' => 'owner@example.com', 'email_verified' => true]));
    $this->get('/auth/google/callback')->assertRedirect('/profile')->assertSessionHas('status', 'Google confirmed it’s you. You can go back to what you were doing.');
    ($this->create)()->assertSessionHasNoErrors();
    expect(Agent::count())->toBe(1);
});

test('a paused agent, or agents turned off, cannot be switched back on from an old session', function () {
    [$agent] = app(AgentService::class)->create($this->owner, ['name' => 'Leaked', 'level' => 'write']);
    app(AgentService::class)->pause($agent, $this->owner);
    $this->ws->forceFill(['settings' => [...$this->ws->settings ?? [], 'agents_enabled' => false]])->save();
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0]);

    $this->post("/acme/settings/agents/{$agent->id}/resume")->assertSessionHasErrors('confirm_access');
    $this->patch('/acme/settings/agent-policy', ['agents_enabled' => true])->assertSessionHasErrors('confirm_access');
    expect($agent->fresh()->status->value)->toBe('paused')->and($this->ws->fresh()->setting('agents_enabled'))->toBeFalse();
});

test('confirming with an already linked account works even when another workspace refuses that method', function () {
    config(['services.google' => ['client_id' => 'g', 'client_secret' => 's', 'redirect' => '/auth/google/callback']]);
    $this->owner->forceFill(['password' => null])->save();
    $this->owner->socialAccounts()->create(['provider' => 'google', 'provider_user_id' => 'g-1', 'email' => 'owner@example.com']);
    makeWorkspace($this->owner, 'strict')->forceFill(['settings' => ['sign_in_methods' => ['password']]])->save();
    useWorkspace($this->ws, $this->owner);
    Socialite::fake('google', SocialiteUser::fake(['id' => 'g-1', 'email' => 'owner@example.com', 'email_verified' => true]));
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0, 'auth.method' => 'google']);

    $this->get('/auth/google/callback')->assertSessionHasNoErrors();
    ($this->create)()->assertSessionHasNoErrors();
    expect(Agent::count())->toBe(1);
});

test('taking access away never asks', function () {
    [$agent] = app(AgentService::class)->create($this->owner, ['name' => 'Old', 'level' => 'read']);
    $member = User::factory()->create();
    addMember($this->project, $member, ProjectRole::Member);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0]);

    $this->post("/acme/settings/agents/{$agent->id}/pause")->assertSessionHasNoErrors();
    $this->delete("/acme/settings/agents/{$agent->id}")->assertSessionHasNoErrors();
    $this->delete("/acme/projects/WEB/members/{$member->id}")->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('project_user', ['user_id' => $member->id]);
    $this->post("/acme/settings/members/{$member->id}/deactivate")->assertSessionHasNoErrors();
    expect($agent->fresh()->status->value)->toBe('revoked');
});
