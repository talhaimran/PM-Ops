<?php

use App\Enums\Entitlement;
use App\Models\AuditLog;
use App\Models\DevLink;
use App\Models\User;
use App\Services\DevLinkService;
use App\Services\Entitlements;
use App\Services\ProjectService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

// Spec 7.14 (7-R16): the inbound endpoint checks size, signature, plan and state, delivery id, JSON and repo, in that order.

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->issue = makeIssue($this->project, $this->ann);
    $this->c = makeGithubConnection($this->project);
    $this->push = ['ref' => 'refs/heads/web-1-login', 'commits' => [], 'head_commit' => null];
});

test('a ping answers 200 with no session cookie, no CSRF token and sets last_event_at', function () {
    Carbon::setTestNow('2026-12-08 10:00:00');
    $response = githubPost($this->c, 'ping', ['zen' => 'Keep it simple.']);

    $response->assertOk()->assertJson(['message' => 'ok'])->assertCookieMissing(config('session.cookie'));
    expect($this->c->fresh()->last_event_at->toDateTimeString())->toBe('2026-12-08 10:00:00')
        ->and($response->getContent())->not->toContain('Keep it simple');
});

test('an unknown hook_id is a 404, before anything else', function () {
    $this->call('POST', '/github/webhook/'.Str::uuid(), [], [], [], ['HTTP_X_GITHUB_EVENT' => 'ping'], '{}')->assertNotFound();
    $this->call('POST', '/github/webhook/not-a-uuid', [], [], [], [], '{}')->assertNotFound();
});

test('a body over github_max_kb, or a Content-Length claiming one, is a 413 before the signature is checked', function () {
    config(['pm.github_max_kb' => 1]);
    $big = json_encode(['repository' => ['full_name' => 'acme/web'], 'pad' => str_repeat('a', 2000)]);

    githubPost($this->c, 'push', $big, secret: 'wrong')->assertStatus(413);
    githubPost($this->c, 'push', '{}', ['CONTENT_LENGTH' => 6 * 1024 * 1024], secret: 'wrong')->assertStatus(413);
});

test('a missing or wrong signature is a 401 and nothing is stored', function () {
    $other = makeGithubConnection(makeProject($this->ann, 'OPS'));

    githubPost($this->c, 'push', $this->push, ['HTTP_X_HUB_SIGNATURE_256' => ''])->assertStatus(401);
    githubPost($this->c, 'push', $this->push, secret: $other->webhook_secret)->assertStatus(401);
    githubPost($this->c, 'push', $this->push, ['HTTP_X_HUB_SIGNATURE_256' => 'sha1=abc'])->assertStatus(401);
    expect(DevLink::count())->toBe(0)->and($this->c->fresh()->last_event_at)->toBeNull();
});

test('Free, a suspended workspace or an archived project is a 403 with a plain reason, nothing stored', function (Closure $change, string $reason) {
    $change($this);
    $audits = AuditLog::count();

    githubPost($this->c, 'push', $this->push)->assertForbidden()->assertJson(['message' => $reason]);
    expect(DevLink::count())->toBe(0)->and(AuditLog::count())->toBe($audits)->and($this->c->fresh()->last_event_at)->toBeNull();
})->with([
    'free' => [fn ($t) => app(Entitlements::class)->set($t->project->workspace, Entitlement::Github, false, 'plan'), "Your plan doesn't include GitHub. Upgrade to use it."],
    'suspended' => [fn ($t) => $t->project->workspace->forceFill(['suspended_at' => now()])->save(), 'This workspace is suspended. You can view and export, but not make changes.'],
    'archived' => [fn ($t) => app(ProjectService::class)->archive($t->project, $t->ann), 'WEB is archived. Restore it to make changes.'],
]);

test('the same X-GitHub-Delivery twice is linked once; the second answers duplicate', function () {
    $headers = ['HTTP_X_GITHUB_DELIVERY' => 'd-1'];
    githubPost($this->c, 'push', $this->push, $headers)->assertOk();
    DevLink::query()->delete();

    githubPost($this->c, 'push', $this->push, $headers)->assertOk()->assertJson(['message' => 'duplicate']);
    expect(DevLink::count())->toBe(0);
});

/** PR 80 review: a worker that dies mid-delivery leaves only a short lease, so GitHub's redelivery is processed once it lapses. */
test('a delivery interrupted mid-processing is a retryable 409 while its lease lasts, then processed on redelivery', function () {
    $headers = ['HTTP_X_GITHUB_DELIVERY' => 'd-2'];
    // What a killed worker leaves: the lease taken before processing, never replaced by the done marker or forgotten.
    Cache::add("pm:gh:{$this->c->hook_id}:d-2", 'processing', now()->addMinutes(5));

    githubPost($this->c, 'push', $this->push, $headers)->assertStatus(409);
    expect(DevLink::count())->toBe(0);

    $this->travel(6)->minutes();
    githubPost($this->c, 'push', $this->push, $headers)->assertOk()->assertJson(['message' => 'ok']);
    expect(DevLink::count())->toBe(1);

    // Done is remembered for the full day, past the lease.
    $this->travel(10)->minutes();
    githubPost($this->c, 'push', $this->push, $headers)->assertOk()->assertJson(['message' => 'duplicate']);
});

test('a delivery that errors is forgotten, so its redelivery is processed at once', function () {
    $headers = ['HTTP_X_GITHUB_DELIVERY' => 'd-3'];
    $this->withoutExceptionHandling();
    $real = app(DevLinkService::class);
    app()->instance(DevLinkService::class, Mockery::mock(DevLinkService::class)->shouldReceive('handle')->andThrow(new RuntimeException('db down'))->getMock());
    expect(fn () => githubPost($this->c, 'push', $this->push, $headers))->toThrow(RuntimeException::class);

    app()->instance(DevLinkService::class, $real);
    githubPost($this->c, 'push', $this->push, $headers)->assertOk()->assertJson(['message' => 'ok']);
    expect(DevLink::count())->toBe(1);
});

test('invalid JSON is a 400 and another repo is a 422, neither echoing the payload', function () {
    githubPost($this->c, 'push', '{"repository": <script>')->assertStatus(400)->assertDontSee('<script>', false);
    githubPost($this->c, 'push', json_encode(['repository' => ['full_name' => 'evil/<script>'], ...$this->push]))->assertStatus(422)->assertDontSee('evil', false);
    expect(DevLink::count())->toBe(0);
});

test('the repo matches case-insensitively and an unhandled event is a 204', function () {
    githubPost($this->c, 'push', json_encode(['repository' => ['full_name' => 'Acme/WEB'], ...$this->push]))->assertOk();
    expect(DevLink::count())->toBe(1);

    githubPost($this->c, 'issues', ['action' => 'opened'])->assertNoContent();
});

test('the route is throttled per hook_id at 600 a minute', function () {
    $other = makeGithubConnection(makeProject($this->ann, 'OPS'));
    foreach (range(1, 600) as $i) {
        githubPost($this->c, 'ping');
    }
    githubPost($this->c, 'ping')->assertStatus(429);
    githubPost($other, 'ping')->assertOk();
});

test('PR 119 review: when processing and clearing the marker both fail, both errors are reported', function () {
    app()->instance(DevLinkService::class, Mockery::mock(DevLinkService::class)->shouldReceive('handle')->andThrow(new RuntimeException('db down'))->getMock());
    $cache = Mockery::mock(Cache::getFacadeRoot())->makePartial();
    Cache::swap($cache);
    $cache->shouldReceive('forget')->with("pm:gh:{$this->c->hook_id}:d-both")->once()->andThrow(new RuntimeException('cache down'));
    Exceptions::fake();

    githubPost($this->c, 'push', $this->push, ['HTTP_X_GITHUB_DELIVERY' => 'd-both'])->assertServerError();

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'db down');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'cache down');
});
