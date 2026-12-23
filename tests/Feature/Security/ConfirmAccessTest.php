<?php

use App\Enums\ProjectRole;
use App\Models\Agent;
use App\Models\User;
use App\Services\AgentService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

// PR 117 follow-up: access that outlives a session (a token, a person, a webhook, an AI endpoint) needs a recent
// password, so a hijacked session can't leave a way back in. Signing in counts for two hours.

const CONFIRM_ROUTES = [
    'agents.store', 'agents.update', 'agents.resume', 'agents.regenerate', 'passport.authorizations.approve', 'settings.agent-policy.update',
    'settings.invitations.store', 'settings.invitations.resend', 'projects.invitations.store',
    'settings.members.update', 'settings.members.reactivate',
    'projects.webhooks.store', 'projects.webhooks.update', 'projects.webhooks.rotate',
    'settings.ai.update',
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

test('without a recent password each one is refused and changes nothing', function (string $method, Closure $path, array $data) {
    [$agent] = app(AgentService::class)->create($this->owner, ['name' => 'Old', 'level' => 'read']);
    $this->member = User::factory()->create();
    addMember($this->project, $this->member, ProjectRole::Member);
    $hash = $agent->token()->value('token');

    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0])
        ->from('/acme/settings/agents')->{$method}($path($this, $agent), $data)
        ->assertRedirect('/acme/settings/agents')->assertSessionHasErrors('confirm_access')
        ->assertSessionHas('confirmAccess', ['hasPassword' => true, 'providers' => []]);

    expect(Agent::count())->toBe(1)->and($agent->fresh()->permission_level->value)->toBe('read')
        ->and($agent->token()->value('token'))->toBe($hash)
        ->and($this->member->workspaceRole($this->ws)->value)->toBe('member');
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
    $this->post("/acme/settings/members/{$member->id}/deactivate")->assertSessionHasNoErrors();
    expect($agent->fresh()->status->value)->toBe('revoked');
});
