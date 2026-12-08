<?php

use App\Models\DevLink;
use App\Models\GithubConnection;
use App\Models\User;
use App\Services\AiRequestGuard;
use App\Services\GithubService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

// Spec 7.14 (Review Focus 4 and 5, GitHub half): hostile inbound requests, and the token and secret never leaking.

beforeEach(function () {
    config(['queue.default' => 'database']);
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['140.82.112.6']);
    $this->logged = [];
    Event::listen(MessageLogged::class, fn (MessageLogged $m) => $this->logged[] = $m->message.json_encode($m->context));
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    makeIssue($this->project, $this->ann);
});
afterEach(fn () => AiRequestGuard::resolveUsing(null));

test('another connection\'s secret, another repo or a forged hook_id never links here', function () {
    $mine = makeGithubConnection($this->project);
    $theirs = makeGithubConnection(makeProject($this->ann, 'OPS'), 'evil/repo');
    $push = ['ref' => 'refs/heads/web-1', 'commits' => []];

    // Their secret on my URL; my URL with their repo, signed with their secret; their URL with my repo.
    githubPost($mine, 'push', $push, secret: $theirs->webhook_secret)->assertStatus(401);
    githubPost($mine, 'push', json_encode(['repository' => ['full_name' => 'evil/repo'], ...$push]), secret: $theirs->webhook_secret)->assertStatus(401);
    githubPost($theirs, 'push', json_encode(['repository' => ['full_name' => 'acme/web'], ...$push]))->assertStatus(422);
    expect(DevLink::count())->toBe(0);
});

test('a PR with a javascript: html_url and a <script> body stores the service-built URL and the raw title as text', function () {
    $c = makeGithubConnection($this->project);
    githubPost($c, 'pull_request', ['action' => 'opened', 'pull_request' => [
        'number' => 7, 'title' => 'WEB-1 <img src=x onerror=alert(1)>', 'body' => '<script>alert(1)</script>', 'state' => 'open', 'draft' => false, 'merged' => false,
        'head' => ['ref' => 'x', 'sha' => sha1('a')], 'updated_at' => '2026-12-08T10:00:00Z', 'html_url' => 'javascript:alert(1)',
    ]])->assertOk();

    expect(DevLink::sole())->url->toBe('https://github.com/acme/web/pull/7')->title->toBe('WEB-1 <img src=x onerror=alert(1)>');
});

test('a branch with characters that break a URL is percent-encoded; a bad sha or PR number links nothing', function () {
    $c = makeGithubConnection($this->project);
    githubPost($c, 'create', ['ref_type' => 'branch', 'ref' => 'web-1/"><script>?#'])->assertOk();
    expect(DevLink::sole()->url)->toBe('https://github.com/acme/web/tree/'.rawurlencode('web-1/"><script>?#'));

    DevLink::query()->delete();
    githubPost($c, 'push', ['ref' => 'refs/heads/main', 'commits' => [['id' => '../../evil', 'message' => 'WEB-1', 'timestamp' => '2026-12-08T10:00:00Z']]])->assertOk();
    githubPost($c, 'pull_request', ['action' => 'opened', 'pull_request' => ['number' => '1/../../x', 'title' => 'WEB-1', 'state' => 'open', 'head' => ['ref' => 'x', 'sha' => sha1('a')], 'updated_at' => '2026-12-08T10:00:00Z']])->assertOk();
    expect(DevLink::count())->toBe(0);
});

test('a malformed payload of the right repo is answered without a 500', function (array $payload) {
    $c = makeGithubConnection($this->project);
    expect(githubPost($c, $payload[0], $payload[1])->getStatusCode())->toBeLessThan(500);
})->with([
    'push without commits' => [['push', ['ref' => 'refs/heads/web-1']]],
    'push with a string commit' => [['push', ['ref' => 'refs/heads/web-1', 'commits' => ['x']]]],
    'pr without pull_request' => [['pull_request', ['action' => 'opened']]],
    'pr with an array title' => [['pull_request', ['action' => 'opened', 'pull_request' => ['number' => 1, 'title' => ['WEB-1'], 'head' => 'x']]]],
    'create with an array ref' => [['create', ['ref_type' => 'branch', 'ref' => ['web-1']]]],
    'status without sha' => [['status', []]],
    'a JSON string' => [['push', '"just a string"']],
]);

test('after connect, inbound deliveries and check events the token and the secret appear in no row, job payload, response, log or exception', function () {
    $token = 'github_pat_SECRET_TOKEN_0123456789abcdef';
    Http::fake(['api.github.com/repos/acme/web' => Http::response([])]);
    ['connection' => $c, 'secret' => $secret] = app(GithubService::class)->connect($this->project, $this->ann, 'acme/web', $token);
    app(GithubService::class)->updateToken($c, $this->ann, $token);

    $responses = [];
    $responses[] = githubPost($c->fresh(), 'pull_request', ['action' => 'opened', 'pull_request' => [
        'number' => 3, 'title' => 'WEB-1', 'state' => 'open', 'draft' => false, 'merged' => false, 'head' => ['ref' => 'web-1', 'sha' => sha1('h')], 'updated_at' => '2026-12-08T10:00:00Z',
    ]])->getContent();
    $responses[] = githubPost($c->fresh(), 'check_run', ['check_run' => ['id' => 1, 'name' => 'build', 'head_sha' => sha1('h'), 'status' => 'completed', 'conclusion' => 'success']])->getContent();
    $responses[] = githubPost($c->fresh(), 'push', [], secret: 'wrong')->getContent();
    expect(DevLink::where('type', 'pr')->sole()->check_status)->toBe('passing');

    // A failed verify whose ConnectionException quotes the token.
    Http::fake(fn () => throw new ConnectionException("cURL error 7 with Authorization: Bearer {$token}"));
    $thrown = '';
    try {
        app(GithubService::class)->updateToken($c->fresh(), $this->ann, $token);
    } catch (Throwable $e) {
        $thrown = $e->getMessage().get_class($e->getPrevious() ?? $e).($e->getPrevious()?->getMessage() ?? '');
    }

    $everywhere = collect([
        DB::table('github_connections')->get(), GithubConnection::all()->toArray(), DB::table('dev_links')->get(), DB::table('audit_logs')->get(),
        DB::table('activities')->get(), DB::table('jobs')->get(), DB::table('failed_jobs')->get(),
    ])->map(fn ($rows) => json_encode($rows))->implode("\n").implode("\n", $this->logged).implode("\n", $responses).$thrown;
    expect($thrown)->not->toBe('')->and($everywhere)->not->toContain($token)->not->toContain($secret);
});
