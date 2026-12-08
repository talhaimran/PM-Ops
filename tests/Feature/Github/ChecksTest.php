<?php

use App\Enums\Entitlement;
use App\Exceptions\PlanLimitReached;
use App\Jobs\RefreshPrChecks;
use App\Models\DevLink;
use App\Models\User;
use App\Services\AiRequestGuard;
use App\Services\Entitlements;
use App\Services\GithubClient;
use App\Services\ProjectService;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

// Spec 7.14 (7-R18): RefreshPrChecks reads check runs and commit statuses and sets the PR rows' check_status.

beforeEach(function () {
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['140.82.112.6']);
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->c = makeGithubConnection($this->project);
    $this->sha = sha1('head');
    $this->row = DevLink::create(['issue_id' => makeIssue($this->project, $this->ann)->id, 'github_connection_id' => $this->c->id, 'type' => 'pr',
        'external_id' => 'acme/web#12', 'title' => 'PR', 'state' => 'open', 'sha' => $this->sha, 'url' => 'https://github.com/acme/web/pull/12']);
    $this->fake = fn (array $runs, array $statuses, int $code = 200) => Http::fake([
        "api.github.com/repos/acme/web/commits/{$this->sha}/check-runs*" => Http::response(['total_count' => count($runs), 'check_runs' => $runs], $code),
        "api.github.com/repos/acme/web/commits/{$this->sha}/status" => Http::response(['state' => 'pending', 'statuses' => $statuses], $code),
    ]);
    $this->run = fn () => app()->call([new RefreshPrChecks($this->c->id, $this->sha), 'handle']);
});
afterEach(fn () => AiRequestGuard::resolveUsing(null));

test('the aggregation table', function (array $runs, array $statuses, ?string $expected) {
    ($this->fake)($runs, $statuses);
    ($this->run)();

    expect($this->row->fresh()->check_status)->toBe($expected);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/check-runs?per_page=100') && $r->hasHeader('Authorization', 'Bearer github_pat_test_token_'.$this->project->id));
})->with([
    'a failure' => [[['status' => 'completed', 'conclusion' => 'success'], ['status' => 'completed', 'conclusion' => 'failure']], [], 'failing'],
    'a cancellation' => [[['status' => 'completed', 'conclusion' => 'cancelled']], [], 'failing'],
    'a timeout' => [[['status' => 'completed', 'conclusion' => 'timed_out']], [], 'failing'],
    'an error status' => [[['status' => 'completed', 'conclusion' => 'success']], [['state' => 'error']], 'failing'],
    'a failure status beats a pending run' => [[['status' => 'in_progress', 'conclusion' => null]], [['state' => 'failure']], 'failing'],
    'queued' => [[['status' => 'queued', 'conclusion' => null], ['status' => 'completed', 'conclusion' => 'success']], [], 'pending'],
    'a pending status' => [[], [['state' => 'pending'], ['state' => 'success']], 'pending'],
    'all success' => [[['status' => 'completed', 'conclusion' => 'success'], ['status' => 'completed', 'conclusion' => 'skipped']], [['state' => 'success']], 'passing'],
    'only neutral' => [[['status' => 'completed', 'conclusion' => 'neutral']], [], null],
    'none (the combined state says pending with no statuses)' => [[], [], null],
]);

test('a 401 from GitHub leaves the status alone and logs the connection id only', function () {
    $this->row->update(['check_status' => 'passing']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$logged) {
        $logged[] = $m->message.json_encode($m->context);
    });
    ($this->fake)([], [], 401);

    ($this->run)();

    expect($this->row->fresh()->check_status)->toBe('passing')
        ->and(implode("\n", $logged))->toContain((string) $this->c->id)->not->toContain('github_pat_')->not->toContain('gh-secret');
});

test('a 500 is thrown for a retry, with a message that quotes no token', function () {
    ($this->fake)([], [], 500);

    expect(fn () => ($this->run)())->toThrow(RuntimeException::class, "GitHub answered HTTP 500 for connection {$this->c->id}.");
    expect($this->row->fresh()->check_status)->toBeNull();
    expect((new RefreshPrChecks($this->c->id, $this->sha))->tries)->toBe(3);
});

test('no open or draft PR with that sha, a gone connection, Free, suspended or archived: no request', function (Closure $change) {
    $change($this);
    Http::fake();

    ($this->run)();
    Http::assertNothingSent();
})->with([
    'merged PR' => [fn ($t) => $t->row->update(['state' => 'merged'])],
    'other sha' => [fn ($t) => $t->row->update(['sha' => sha1('other')])],
    'disconnected' => [fn ($t) => $t->c->delete()],
    'free' => [fn ($t) => app(Entitlements::class)->set($t->project->workspace, Entitlement::Github, false, 'plan')],
    'suspended' => [fn ($t) => $t->project->workspace->forceFill(['suspended_at' => now()])->save()],
    'archived' => [fn ($t) => app(ProjectService::class)->archive($t->project, $t->ann)],
]);

test('checkStatus refuses on Free before any request', function () {
    app(Entitlements::class)->set($this->project->workspace, Entitlement::Github, false, 'plan');
    Http::fake();

    expect(fn () => app(GithubClient::class)->checkStatus($this->c, $this->sha))->toThrow(PlanLimitReached::class);
    Http::assertNothingSent();
});

test('a draft PR row is refreshed too, and rows of another connection with the same sha are not', function () {
    $this->row->update(['state' => 'draft']);
    $other = makeGithubConnection(makeProject($this->ann, 'OPS'), 'acme/web');
    $otherRow = DevLink::create(['issue_id' => makeIssue($other->project, $this->ann)->id, 'github_connection_id' => $other->id, 'type' => 'pr',
        'external_id' => 'acme/web#12', 'title' => 'PR', 'state' => 'open', 'sha' => $this->sha, 'url' => 'https://github.com/acme/web/pull/12']);
    ($this->fake)([['status' => 'completed', 'conclusion' => 'success']], []);

    ($this->run)();
    expect($this->row->fresh()->check_status)->toBe('passing')->and($otherRow->fresh()->check_status)->toBeNull();
});
