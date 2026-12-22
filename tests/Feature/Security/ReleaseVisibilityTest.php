<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Enums\VersionStatus;
use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\ProjectService;
use App\Services\VersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * Review Focus 3 (step 8): every path that must not release (no confirm, confirm false or "true", Viewers, read-only
 * tokens and agents, archived projects, suspended workspaces) changes nothing and writes no webhook or audit row.
 * Review Focus 4: what the releaser can't see (another project's blocker, a deleted issue, a stray row from another
 * project) is never counted, named or moved.
 */

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['name' => 'Ann Admin']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->svc = app(VersionService::class);
    $this->v10 = $this->svc->create($this->web, $this->ann, ['name' => '1.0']);
    $this->svc->create($this->web, $this->ann, ['name' => '1.1']);
    $this->a = makeIssue($this->web, $this->ann, ['title' => 'Open', 'fix_versions' => ['1.0']]);
    makeIssue($this->web, $this->ann, ['title' => 'Finished', 'status' => 'Done', 'fix_versions' => ['1.0']]);
    makeWebhook($this->web, $this->ann);
    WebhookDelivery::query()->delete();
    $this->mcp = fn (string $token, array $args) => asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'release_version', 'arguments' => (object) ['project' => 'WEB', 'version' => '1.0', ...$args]]]);
});

/** What a release would change: the version, the issues' fix versions and edit counters, audit and webhook rows. */
function releaseSnapshot($t): array
{
    return [
        $t->v10->fresh()->only(['status', 'released_at', 'release_date']),
        DB::table('issue_fix_versions')->orderBy('issue_id')->orderBy('version_id')->get()->map(fn ($r) => (array) $r)->all(),
        Issue::withTrashed()->orderBy('id')->pluck('version')->all(),
        AuditLog::where('action', 'version.released')->count(),
        WebhookDelivery::count(),
    ];
}

test('a path that may not release changes nothing: no webhook row, no audit row', function (Closure $call) {
    $before = releaseSnapshot($this);

    $response = $call($this);

    expect($response->getContent())->not->toContain('Released 1.0')
        ->and(releaseSnapshot($this))->toBe($before)
        ->and($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased);
})->with([
    'REST without confirm' => [fn ($t) => asToken(makeAgent($t->ann, AgentLevel::Write)[1])
        ->postJson('/api/v1/projects/WEB/versions/1.0/release', ['move_open_issues_to' => '1.1'])->assertOk()->assertJsonPath('meta.released', false)],
    'REST confirm false' => [fn ($t) => asToken(makeAgent($t->ann, AgentLevel::Write)[1])
        ->postJson('/api/v1/projects/WEB/versions/1.0/release', ['move_open_issues_to' => '1.1', 'confirm' => false])->assertOk()->assertJsonPath('meta.released', false)],
    'REST confirm "true" (a string)' => [fn ($t) => asToken(makeAgent($t->ann, AgentLevel::Write)[1])
        ->postJson('/api/v1/projects/WEB/versions/1.0/release', ['move_open_issues_to' => '1.1', 'confirm' => 'true'])->assertUnprocessable()->assertJsonValidationErrors('confirm')],
    'MCP without confirm' => [fn ($t) => ($t->mcp)(makeAgent($t->ann, AgentLevel::Write)[1], ['move_open_issues_to' => '1.1'])->assertOk()->assertSee('Preview only')],
    'MCP confirm false' => [fn ($t) => ($t->mcp)(makeAgent($t->ann, AgentLevel::Write)[1], ['move_open_issues_to' => '1.1', 'confirm' => false])->assertOk()->assertSee('Preview only')],
    'MCP confirm "true" (a string)' => [fn ($t) => ($t->mcp)(makeAgent($t->ann, AgentLevel::Write)[1], ['move_open_issues_to' => '1.1', 'confirm' => 'true'])->assertJsonPath('result.isError', true)],
    'a Viewer over REST' => [fn ($t) => apiAsPersonViewer($t)->postJson('/api/v1/projects/WEB/versions/1.0/release', ['confirm' => true])->assertForbidden()],
    "a Viewer's write agent over REST" => [fn ($t) => asToken(makeAgent(addMember($t->web, User::factory()->create(), ProjectRole::Viewer), AgentLevel::Write)[1])
        ->postJson('/api/v1/projects/WEB/versions/1.0/release', ['confirm' => true])->assertForbidden()],
    "a Viewer's write agent over MCP" => [fn ($t) => ($t->mcp)(makeAgent(addMember($t->web, User::factory()->create(), ProjectRole::Viewer), AgentLevel::Write)[1], ['confirm' => true])->assertJsonPath('result.isError', true)],
    'a read-level agent over REST' => [fn ($t) => asToken(makeAgent($t->ann, AgentLevel::Read)[1])->postJson('/api/v1/projects/WEB/versions/1.0/release', ['confirm' => true])->assertForbidden()],
    'a read-level agent over MCP' => [fn ($t) => ($t->mcp)(makeAgent($t->ann, AgentLevel::Read)[1], ['confirm' => true])->assertJsonPath('result.isError', true)],
    'an agent limited to another project' => [fn ($t) => asToken(makeAgent($t->ann, AgentLevel::Write, ['OPS'])[1])->postJson('/api/v1/projects/WEB/versions/1.0/release', ['confirm' => true])->assertNotFound()],
    'an archived project over REST' => [function ($t) {
        $plain = makeAgent($t->ann, AgentLevel::Write)[1];
        app(ProjectService::class)->archive($t->web, $t->ann);
        WebhookDelivery::query()->delete();

        return asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.0/release', ['confirm' => true])->assertForbidden();
    }],
    'an archived project over MCP' => [function ($t) {
        $plain = makeAgent($t->ann, AgentLevel::Write)[1];
        app(ProjectService::class)->archive($t->web, $t->ann);
        WebhookDelivery::query()->delete();

        return ($t->mcp)($plain, ['confirm' => true])->assertJsonPath('result.isError', true);
    }],
    'a suspended workspace over REST' => [function ($t) {
        $plain = makeAgent($t->ann, AgentLevel::Write)[1];
        $t->ws->forceFill(['suspended_at' => now()])->save();

        return asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.0/release', ['confirm' => true])->assertForbidden()->assertJsonPath('error', 'workspace_suspended');
    }],
    'a suspended workspace over MCP' => [function ($t) {
        $plain = makeAgent($t->ann, AgentLevel::Write)[1];
        $t->ws->forceFill(['suspended_at' => now()])->save();

        return ($t->mcp)($plain, ['confirm' => true])->assertJsonPath('result.isError', true)->assertSee('workspace_suspended');
    }],
]);

/** A Viewer of WEB signed in as a person (no token). */
function apiAsPersonViewer($t)
{
    apiAsPerson(addMember($t->web, User::factory()->create(), ProjectRole::Viewer));

    return test();
}

test("a blocker in a project the releaser can't see is never counted or named", function () {
    $blocker = makeIssue($this->ops, $this->ann, ['title' => 'OPS secret blocker']);
    app(LinkService::class)->link($blocker, 'blocks', $this->a, $this->ann);
    $bob = addMember($this->web, User::factory()->create(), ProjectRole::Member);

    $codes = fn (array $warnings) => array_column($warnings, 'count', 'code');
    expect($codes($this->svc->summary($this->v10, $this->ann)['warnings']))->toBe(['open_issues' => 1, 'blocked' => 1])
        ->and($codes($this->svc->summary($this->v10, $bob)['warnings']))->toBe(['open_issues' => 1])
        ->and(json_encode($this->svc->summary($this->v10, $this->ann)))->not->toContain('OPS');

    // Ann's own agent, limited to WEB, doesn't see OPS either.
    [, $plain] = makeAgent($this->ann, AgentLevel::Write, ['WEB']);
    $response = asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.0/release', [])->assertOk();
    expect(array_column($response->json('meta.warnings'), 'code'))->toBe(['open_issues'])
        ->and($response->getContent())->not->toContain('OPS')->not->toContain('secret');
});

test('a deleted issue in the version is never counted, moved or sent', function () {
    $gone = makeIssue($this->web, $this->ann, ['title' => 'Gone', 'fix_versions' => ['1.0'], 'story_points' => 8]);
    app(IssueService::class)->delete($gone, $this->ann);
    $version = $gone->fresh()->version;
    WebhookDelivery::query()->delete();

    expect($this->svc->summary($this->v10, $this->ann))->toMatchArray(['open' => 1, 'resolved' => 1, 'points' => ['total' => 0.0, 'done' => 0.0]]);
    $result = $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);

    expect($result['moved'])->toBe(1)
        ->and(DB::table('issue_fix_versions')->where('issue_id', $gone->id)->pluck('version_id')->all())->toBe([$this->v10->id])
        ->and(Issue::withTrashed()->find($gone->id)->version)->toBe($version);
    $payload = WebhookDelivery::where('event', 'version.released')->sole()->payload;
    expect($payload['version']['issues'])->toEqual(['total' => 1, 'resolved' => 1, 'open' => 0])
        ->and(json_encode($payload))->not->toContain('Gone')->not->toContain('WEB-');
});

test("an issue of another project carrying this version is never counted or moved, even by someone who sees both; an agent's release moves only what it sees", function () {
    $stray = makeIssue($this->ops, $this->ann, ['title' => 'OPS stray']);
    DB::table('issue_fix_versions')->insert(['issue_id' => $stray->id, 'version_id' => $this->v10->id]);

    expect($this->svc->summary($this->v10, $this->ann))->toMatchArray(['open' => 1, 'resolved' => 1]);

    [, $plain] = makeAgent($this->ann, AgentLevel::Write, ['WEB']);
    asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.0/release', ['move_open_issues_to' => '1.1', 'confirm' => true])
        ->assertOk()->assertJsonPath('meta.moved', 1);

    expect(DB::table('issue_fix_versions')->where('issue_id', $stray->id)->pluck('version_id')->all())->toBe([$this->v10->id])
        ->and($stray->fresh()->version)->toBe(1);
    $payload = WebhookDelivery::where('event', 'version.released')->sole()->payload;
    expect($payload['version']['issues'])->toEqual(['total' => 1, 'resolved' => 1, 'open' => 0])
        ->and(json_encode($payload))->not->toContain('OPS');
});
