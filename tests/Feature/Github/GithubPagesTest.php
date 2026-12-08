<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\AuditLog;
use App\Models\GithubConnection;
use App\Models\User;
use App\Services\AiRequestGuard;
use App\Services\Entitlements;
use Illuminate\Support\Facades\Http;

// Spec 7.14 (7-R15, 7-R20): the GitHub settings page. Web only, for people who manage the project; the URL and secret show once.

beforeEach(function () {
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['140.82.112.6']);
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->member = addMember($this->project, User::factory()->create(), ProjectRole::Member);
    $this->base = w('/projects/WEB/github');
    $this->token = 'github_pat_11ABCDEFG0123456789_abcdefghijklmnop';
    $this->props = fn ($response) => $response->viewData('page')['props'];
});
afterEach(fn () => AiRequestGuard::resolveUsing(null));

test('a project Admin connects a repo: the URL and secret come once, in the flash, and encryptHistory is on', function () {
    Http::fake(['api.github.com/repos/acme/web' => Http::response(['full_name' => 'acme/web'])]);

    $this->actingAs($this->ann)->post($this->base, ['repo' => 'acme/web', 'token' => $this->token])->assertRedirect($this->base);
    $connection = GithubConnection::sole();

    $page = $this->get($this->base)->viewData('page');
    expect($page['encryptHistory'])->toBeTrue()
        ->and($page['props']['flash']['githubSecret'])->toMatchArray(['value' => $connection->webhook_secret, 'url' => $connection->webhookUrl(), 'repo' => 'acme/web']);

    // Gone on the next visit, and never in the connection list.
    $next = $this->get($this->base)->viewData('page');
    expect($next['props']['flash']['githubSecret'])->toBeNull()
        ->and($next['props']['connections'])->toEqual([['id' => $connection->id, 'repo' => 'acme/web', 'last_event_at' => null]])
        ->and(json_encode($next['props']))->not->toContain($this->token)->not->toContain($connection->webhook_secret)->not->toContain($connection->hook_id);
});

test('only project Admins see, connect, update and disconnect', function () {
    $c = makeGithubConnection($this->project);

    // A Member is refused; a stranger can't tell the project exists.
    foreach ([[$this->member, 403], [User::factory()->create(), 404]] as [$user, $status]) {
        $this->actingAs($user)->get($this->base)->assertStatus($status);
        $this->actingAs($user)->post($this->base, ['repo' => 'acme/web', 'token' => $this->token])->assertStatus($status);
        $this->actingAs($user)->patch("{$this->base}/{$c->id}", ['token' => $this->token])->assertStatus($status);
        $this->actingAs($user)->delete("{$this->base}/{$c->id}")->assertStatus($status);
    }
    Http::assertNothingSent();
    expect(GithubConnection::count())->toBe(1);
});

test('a refused token shows the message on the form and stores nothing', function () {
    Http::fake(['api.github.com/*' => Http::response([], 404)]);

    $this->actingAs($this->ann)->from($this->base)->post($this->base, ['repo' => 'acme/web', 'token' => $this->token])
        ->assertRedirect($this->base)->assertSessionHasErrors('token');
    expect(GithubConnection::count())->toBe(0);
});

/** PR 81 review: a refused token (GitHub's answer or the format check, connect or update) is never kept as old input. */
test('a refused token is not flashed to the session as old input', function () {
    Http::fake(['api.github.com/*' => Http::response([], 404)]);
    $connection = makeGithubConnection($this->project);

    $this->actingAs($this->ann)->from($this->base)->post($this->base, ['repo' => 'acme/api', 'token' => $this->token])->assertSessionHasErrors('token');
    expect(session()->getOldInput())->toHaveKey('repo')->not->toHaveKey('token');

    $this->from($this->base)->patch("{$this->base}/{$connection->id}", ['token' => 'not a token'])->assertSessionHasErrors('token');
    expect(session()->getOldInput())->not->toHaveKey('token')
        ->and(json_encode($this->get($this->base)->viewData('page')['props']))->not->toContain($this->token)->not->toContain('not a token');
});

test('update token replaces the stored token and the page never carries it', function () {
    $c = makeGithubConnection($this->project);
    Http::fake(['api.github.com/repos/acme/web' => Http::response([])]);

    $this->actingAs($this->ann)->patch("{$this->base}/{$c->id}", ['token' => $this->token])->assertRedirect();
    expect($c->fresh()->token)->toBe($this->token)->and(AuditLog::where('action', 'github.token_updated')->count())->toBe(1);
    // The repo is fixed: sending one is refused.
    $this->actingAs($this->ann)->patch("{$this->base}/{$c->id}", ['token' => $this->token, 'repo' => 'evil/repo'])->assertSessionHasErrors('repo');
    expect(json_encode(($this->props)($this->get($this->base))))->not->toContain($this->token);
});

test('disconnect removes the connection and audits it', function () {
    $c = makeGithubConnection($this->project);

    $this->actingAs($this->ann)->delete("{$this->base}/{$c->id}")->assertRedirect($this->base);
    expect(GithubConnection::count())->toBe(0)->and(AuditLog::where('action', 'github.disconnected')->count())->toBe(1);
});

test('another project\'s connection id is a 404 here', function () {
    $ops = makeProject($this->ann, 'OPS');
    $other = makeGithubConnection($ops, 'acme/ops');

    $this->actingAs($this->ann)->patch("{$this->base}/{$other->id}", ['token' => $this->token])->assertNotFound();
    $this->actingAs($this->ann)->delete("{$this->base}/{$other->id}")->assertNotFound();
    expect(GithubConnection::count())->toBe(1);
});

test('on Free the page lists connections read-only and connect opens the plan-limit dialog data', function () {
    $c = makeGithubConnection($this->project);
    app(Entitlements::class)->set($this->project->workspace, Entitlement::Github, false, 'plan');

    $props = ($this->props)($this->actingAs($this->ann)->get($this->base)->assertOk());
    expect($props['paused'])->toBeTrue()->and($props['connections'])->toHaveCount(1);

    $this->actingAs($this->ann)->from($this->base)->post($this->base, ['repo' => 'acme/other', 'token' => $this->token])->assertRedirect($this->base)
        ->assertSessionHas('planLimit', fn ($p) => $p['limit'] === 'github');
    $this->actingAs($this->ann)->from($this->base)->patch("{$this->base}/{$c->id}", ['token' => $this->token])->assertSessionHas('planLimit');
    Http::assertNothingSent();

    // Disconnecting still works: nothing is kept hostage.
    $this->actingAs($this->ann)->delete("{$this->base}/{$c->id}")->assertRedirect();
    expect(GithubConnection::count())->toBe(0);
});
