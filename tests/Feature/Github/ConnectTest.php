<?php

use App\Enums\Entitlement;
use App\Exceptions\PlanLimitReached;
use App\Models\AuditLog;
use App\Models\DevLink;
use App\Models\GithubConnection;
use App\Models\User;
use App\Services\AiRequestGuard;
use App\Services\Entitlements;
use App\Services\GithubService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

// Spec 7.14 (7-R14, 7-R15): connect verifies the token through the guard, returns the URL and secret once, audits without them.

beforeEach(function () {
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['140.82.112.6']);
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->github = app(GithubService::class);
    $this->token = 'github_pat_11ABCDEFG0123456789_abcdefghijklmnop';
});
afterEach(fn () => AiRequestGuard::resolveUsing(null));

function githubError(Closure $call): string
{
    try {
        $call();
    } catch (ValidationException $e) {
        return $e->getMessage();
    }

    return 'saved';
}

test('connect verifies the token against the repo, stores it encrypted, and returns the URL and secret once', function () {
    Http::fake(['api.github.com/repos/acme/web' => Http::response(['full_name' => 'acme/web'])]);

    ['connection' => $c, 'url' => $url, 'secret' => $secret] = $this->github->connect($this->project, $this->ann, 'Acme/Web', $this->token);

    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/acme/web' && $r->hasHeader('Authorization', "Bearer {$this->token}"));
    expect($c->fresh())->repo->toBe('acme/web')->token->toBe($this->token)->webhook_secret->toBe($secret)->created_by->toBe($this->ann->id)
        ->and($url)->toBe(url("/github/webhook/{$c->hook_id}"))
        ->and(strlen($secret))->toBeGreaterThanOrEqual(40)
        ->and($c->fresh()->toArray())->not->toHaveKey('token')->not->toHaveKey('webhook_secret')
        ->and(json_encode(DB::table('github_connections')->get()))->not->toContain($this->token)->not->toContain($secret);

    $log = AuditLog::where('action', 'github.connected')->sole();
    expect($log->metadata)->toEqual(['project' => 'WEB', 'repo' => 'acme/web'])
        ->and(json_encode($log->toArray()))->not->toContain($this->token)->not->toContain($secret);
});

test('a token GitHub refuses (404) is refused with the message and nothing is stored', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

    expect(githubError(fn () => $this->github->connect($this->project, $this->ann, 'acme/web', $this->token)))
        ->toBe("This token can't read acme/web. Give it read access to that repository.")
        ->and(GithubConnection::count())->toBe(0)->and(AuditLog::where('action', 'like', 'github.%')->count())->toBe(0);
});

test('a GitHub that can\'t be reached is refused without quoting the request', function () {
    Http::fake(fn () => throw new ConnectionException("cURL error 7 sending Authorization: Bearer {$this->token}"));

    $message = githubError(fn () => $this->github->connect($this->project, $this->ann, 'acme/web', $this->token));
    expect($message)->toBe('GitHub could not be reached. Try again.')->and(GithubConnection::count())->toBe(0);
});

test('bad repo names and tokens are refused before any request', function (string $repo, string $token) {
    expect(githubError(fn () => $this->github->connect($this->project, $this->ann, $repo, $token)))->not->toBe('saved');
    Http::assertNothingSent();
})->with([
    'path traversal' => ['acme/../web', 'github_pat_11ABCDEFG0123456789_abcdefghijklmnop'],
    'no owner' => ['web', 'github_pat_11ABCDEFG0123456789_abcdefghijklmnop'],
    'query' => ['acme/web?x=1', 'github_pat_11ABCDEFG0123456789_abcdefghijklmnop'],
    'too long' => ['acme/'.str_repeat('a', 140), 'github_pat_11ABCDEFG0123456789_abcdefghijklmnop'],
    'token with a newline' => ['acme/web', "github_pat_11ABCDEFG\nX-Evil: 1"],
    'empty token' => ['acme/web', ''],
]);

test('the same repo twice on a project is refused; another project may connect it', function () {
    Http::fake(['api.github.com/repos/acme/web' => Http::response([])]);
    $this->github->connect($this->project, $this->ann, 'acme/web', $this->token);

    expect(githubError(fn () => $this->github->connect($this->project, $this->ann, 'ACME/web', $this->token)))->toBe('WEB is already connected to acme/web.');
    $ops = makeProject($this->ann, 'OPS');
    $this->github->connect($ops, $this->ann, 'acme/web', $this->token);
    expect(GithubConnection::count())->toBe(2);
});

test('updateToken re-verifies and audits github.token_updated without the token', function () {
    Http::fake(['api.github.com/repos/acme/web' => Http::sequence()->push([])->push([], 401)->push([])]);
    $c = $this->github->connect($this->project, $this->ann, 'acme/web', $this->token)['connection'];

    expect(githubError(fn () => $this->github->updateToken($c, $this->ann, 'github_pat_refused_000000000000')))->toBe("This token can't read acme/web. Give it read access to that repository.")
        ->and($c->fresh()->token)->toBe($this->token);

    $this->github->updateToken($c, $this->ann, 'github_pat_new_0000000000000000000');
    expect($c->fresh()->token)->toBe('github_pat_new_0000000000000000000');
    $log = AuditLog::where('action', 'github.token_updated')->sole();
    expect($log->metadata)->toEqual(['project' => 'WEB', 'repo' => 'acme/web'])->and(json_encode($log))->not->toContain('github_pat_');
});

test('disconnect deletes the connection, keeps its dev links and audits github.disconnected', function () {
    $c = makeGithubConnection($this->project);
    $issue = makeIssue($this->project, $this->ann);
    DevLink::create(['issue_id' => $issue->id, 'github_connection_id' => $c->id, 'type' => 'branch', 'external_id' => 'acme/web:web-1', 'title' => 'web-1', 'url' => 'https://github.com/acme/web/tree/web-1']);

    $this->github->disconnect($c, $this->ann);

    expect(GithubConnection::count())->toBe(0)->and(DevLink::sole())->github_connection_id->toBeNull()
        ->and(AuditLog::where('action', 'github.disconnected')->sole()->metadata)->toEqual(['project' => 'WEB', 'repo' => 'acme/web']);
});

test('Free (github=false) refuses connect and token update before any request', function () {
    $c = makeGithubConnection($this->project, 'acme/old');
    app(Entitlements::class)->set($this->project->workspace, Entitlement::Github, false, 'plan');

    expect(fn () => $this->github->connect($this->project, $this->ann, 'acme/web', $this->token))->toThrow(PlanLimitReached::class, "Your plan doesn't include GitHub.");
    expect(fn () => $this->github->updateToken($c, $this->ann, $this->token))->toThrow(PlanLimitReached::class);
    Http::assertNothingSent();
    expect(GithubConnection::count())->toBe(1);
});

test('the verify call goes through the guard: an api host resolving to a private address is refused with no request', function () {
    AiRequestGuard::resolveUsing(fn () => ['10.0.0.5']);
    Http::fake();

    expect(githubError(fn () => $this->github->connect($this->project, $this->ann, 'acme/web', $this->token)))->toContain('private or reserved address');
    Http::assertNothingSent();
});
