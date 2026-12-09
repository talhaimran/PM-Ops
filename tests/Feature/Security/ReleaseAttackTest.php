<?php

use App\Enums\AgentLevel;
use App\Enums\VersionStatus;
use App\Enums\WorkspaceRole;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\LinkService;
use App\Services\VersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/*
 * PR 3 review (step 8): attacks on version release beyond what ReleaseTest / ReleaseVisibilityTest pin. Each test asserts
 * the safe behaviour; a failing one is a finding.
 */

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['name' => 'Ann Admin']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->svc = app(VersionService::class);
    $this->v10 = $this->svc->create($this->web, $this->ann, ['name' => '1.0']);
    $this->v11 = $this->svc->create($this->web, $this->ann, ['name' => '1.1']);
    $this->a = makeIssue($this->web, $this->ann, ['title' => 'Open A', 'fix_versions' => ['1.0']]);
    makeWebhook($this->web, $this->ann);
    WebhookDelivery::query()->delete();
    $this->mcp = fn (string $token, array $args) => asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'release_version', 'arguments' => (object) $args]]);
});

/** Everything a release could write in this workspace. */
function attackSnapshot(): array
{
    return [
        DB::table('versions')->orderBy('id')->get(['id', 'status', 'released_at', 'release_date'])->map(fn ($r) => (array) $r)->all(),
        DB::table('issue_fix_versions')->orderBy('issue_id')->orderBy('version_id')->get()->map(fn ($r) => (array) $r)->all(),
        Issue::withTrashed()->orderBy('id')->pluck('version')->all(),
        Activity::count(),
        AuditLog::where('action', 'version.released')->count(),
        WebhookDelivery::count(),
    ];
}

function fixNames(Issue $issue): array
{
    return $issue->fresh()->fixVersions()->pluck('versions.name')->sort()->values()->all();
}

test('a workspace Admin who has not joined the project can neither preview nor release', function () {
    $boss = User::factory()->create();
    $this->ws->addMember($boss, WorkspaceRole::Admin);
    $boss->forceFill(['current_workspace_id' => $this->ws->id])->save();
    $before = attackSnapshot();

    apiAsPerson($boss);
    $this->postJson('/api/v1/projects/WEB/versions/1.0/release', ['move_open_issues_to' => '1.1', 'confirm' => true])->assertForbidden();
    $this->postJson('/api/v1/projects/WEB/versions/1.0/release', [])->assertForbidden();

    expect(attackSnapshot())->toBe($before);
});

test("another workspace's token can't reach this workspace's version or target by id", function () {
    $zed = User::factory()->create();
    makeWorkspace($zed, 'zeta');
    $zweb = makeProject($zed, 'WEB');
    $z20 = app(VersionService::class)->create($zweb, $zed, ['name' => '2.0']);
    [, $plain] = makeAgent($zed, AgentLevel::Write);
    useWorkspace($this->ws);
    $before = attackSnapshot();

    asToken($plain)->postJson("/api/v1/projects/WEB/versions/{$this->v10->id}/release", ['confirm' => true])->assertNotFound()
        ->assertJsonMissing(['1.1']);
    asToken($plain)->postJson('/api/v1/projects/WEB/versions/2.0/release', ['move_open_issues_to' => (string) $this->v11->id, 'confirm' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('move_open_issues_to');
    ($this->mcp)($plain, ['project' => 'WEB', 'version' => (string) $this->v10->id, 'confirm' => true])->assertJsonPath('result.isError', true);

    expect(attackSnapshot())->toBe($before)
        ->and($z20->fresh()->status)->toBe(VersionStatus::Unreleased);
});

test("another project's version id under this project's path is not found and stays unreleased", function () {
    $opsV = $this->svc->create($this->ops, $this->ann, ['name' => 'ops-1']);
    makeIssue($this->ops, $this->ann, ['title' => 'OPS open', 'fix_versions' => ['ops-1']]);
    [, $plain] = makeAgent($this->ann, AgentLevel::Write);
    $before = attackSnapshot();

    asToken($plain)->postJson("/api/v1/projects/WEB/versions/{$opsV->id}/release", ['confirm' => true])->assertNotFound()
        ->assertJsonPath('errors.version.0', fn ($m) => str_contains($m, 'Versions: 1.0, 1.1') || str_contains($m, 'Versions: 1.1, 1.0'));
    ($this->mcp)($plain, ['project' => 'WEB', 'version' => 'ops-1', 'confirm' => true])->assertJsonPath('result.isError', true);

    expect(attackSnapshot())->toBe($before);
});

test('confirm strings other than a boolean are refused and change nothing', function (mixed $confirm) {
    [, $plain] = makeAgent($this->ann, AgentLevel::Write);
    $before = attackSnapshot();

    asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.0/release', ['move_open_issues_to' => '1.1', 'confirm' => $confirm])
        ->assertUnprocessable()->assertJsonValidationErrors('confirm');
    ($this->mcp)($plain, ['project' => 'WEB', 'version' => '1.0', 'move_open_issues_to' => '1.1', 'confirm' => $confirm])->assertJsonPath('result.isError', true);

    expect(attackSnapshot())->toBe($before);
})->with(['yes', 'on', 'TRUE', 'an array' => [[[true]]]]);

test('an open issue that also holds an archived fix version is moved and keeps the archived one', function () {
    $this->svc->create($this->web, $this->ann, ['name' => '0.8']);
    $mixed = makeIssue($this->web, $this->ann, ['title' => 'Mixed', 'fix_versions' => ['0.8', '1.0']]);
    $this->svc->update($this->svc->resolve($this->web, '0.8'), $this->ann, ['status' => 'archived']);

    $result = $this->svc->release($this->v10->fresh(), $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);

    expect($result['moved'])->toBe(2)
        ->and(fixNames($mixed))->toBe(['0.8', '1.1'])
        ->and($this->v10->fresh()->status)->toBe(VersionStatus::Released);
});

test('an open issue already on the target ends with one target row, not two', function () {
    $both = makeIssue($this->web, $this->ann, ['title' => 'Both', 'fix_versions' => ['1.0', '1.1']]);

    $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);

    expect(DB::table('issue_fix_versions')->where('issue_id', $both->id)->pluck('version_id')->all())->toBe([$this->v11->id]);
});

test('an issue with 1.0 only as an affects version is not moved and its edit counter stays', function () {
    $affects = makeIssue($this->web, $this->ann, ['title' => 'Affected', 'affects_versions' => ['1.0']]);
    $version = $affects->fresh()->version;

    $result = $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);

    expect($result['moved'])->toBe(1)
        ->and($affects->fresh()->version)->toBe($version)
        ->and($affects->fresh()->affectsVersions()->pluck('versions.name')->all())->toBe(['1.0'])
        ->and(fixNames($affects))->toBe([]);
});

test('a refused release (already released, or a date before the start) writes no activity, audit or webhook row', function () {
    $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);
    $v12 = $this->svc->create($this->web, $this->ann, ['name' => '1.2', 'start_date' => '2026-12-10']);
    makeIssue($this->web, $this->ann, ['title' => 'On 1.2', 'fix_versions' => ['1.2']]);
    $before = attackSnapshot();
    [, $plain] = makeAgent($this->ann, AgentLevel::Write);

    asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.0/release', ['move_open_issues_to' => '1.1', 'confirm' => true])->assertUnprocessable();
    asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.2/release', ['move_open_issues_to' => '1.1', 'release_date' => '2026-12-01', 'confirm' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('release_date');
    asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.2/release', ['release_date' => '2026-02-30', 'confirm' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('release_date');

    expect(attackSnapshot())->toBe($before)->and($v12->fresh()->status)->toBe(VersionStatus::Unreleased);
});

test("another project's webhook subscribed to version.released gets nothing, and the payload counts only WEB", function () {
    $opsHook = makeWebhook($this->ops, $this->ann, ['events' => ['version.released', 'issue.updated']])['webhook'];
    $this->svc->create($this->ops, $this->ann, ['name' => '1.0']);
    makeIssue($this->ops, $this->ann, ['title' => 'OPS on its own 1.0', 'fix_versions' => ['1.0']]);
    WebhookDelivery::query()->delete();

    $this->svc->release($this->v10, $this->ann, ['confirm' => true]);

    expect(WebhookDelivery::where('webhook_id', $opsHook->id)->count())->toBe(0);
    $payload = WebhookDelivery::where('event', 'version.released')->sole()->payload;
    expect($payload['version']['issues'])->toEqual(['total' => 1, 'resolved' => 0, 'open' => 1])
        ->and($payload['version']['open_issues_moved_to'])->toBeNull()
        ->and(json_encode($payload))->not->toContain('OPS');
});

test('the version description in the payload carries no email address, a member or not', function () {
    $this->svc->update($this->v10, $this->ann, ['description' => "Ask {$this->ann->email} or stranger@outside.example"]);
    WebhookDelivery::query()->delete();

    $this->svc->release($this->v10->fresh(), $this->ann, ['confirm' => true]);

    $payload = WebhookDelivery::where('event', 'version.released')->sole()->payload;
    expect($payload['version']['description'])->toBe('Ask Ann Admin or [email]')
        ->and(json_encode($payload))->not->toContain('@');
});

test('a blocked open issue in progress is moved without the 2-D4 confirm gate and its status stays', function () {
    $b = makeIssue($this->web, $this->ann, ['title' => 'Blocked', 'status' => 'In Progress', 'fix_versions' => ['1.0']]);
    $blocker = makeIssue($this->web, $this->ann, ['title' => 'Blocker']);
    app(LinkService::class)->link($blocker, 'blocks', $b, $this->ann);

    $result = $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);

    expect($result['moved'])->toBe(2)
        ->and(fixNames($b))->toBe(['1.1'])
        ->and($b->fresh()->status->name)->toBe('In Progress')
        ->and(array_column($result['warnings'], 'count', 'code'))->toBe(['open_issues' => 2, 'blocked' => 1]);
});

test('MCP: a target given by id moves the issues and the reply names the target', function () {
    [, $plain] = makeAgent($this->ann, AgentLevel::Write, ['WEB']);

    ($this->mcp)($plain, ['project' => 'WEB', 'version' => (string) $this->v10->id, 'move_open_issues_to' => (string) $this->v11->id, 'confirm' => true])
        ->assertOk()->assertSee('Released 1.0; 1 open issue moved to 1.1.');

    expect(fixNames($this->a))->toBe(['1.1']);
});

test('an issue deleted while the release runs is skipped; the release still succeeds', function () {
    // Fix round 1: the release locks its open issues right after the project and workspace rows, so a concurrent delete
    // either waits for the release (tests/Integration/ReleaseConcurrencyTest) or committed before the lock. This is the
    // second case: the delete lands right after the project lock, before the issues are read and locked.
    $b = makeIssue($this->web, $this->ann, ['title' => 'Open B', 'fix_versions' => ['1.0']]);
    $deleted = false;
    DB::listen(function ($query) use (&$deleted) {
        if (! $deleted && str_starts_with($query->sql, 'select * from `projects`') && str_ends_with($query->sql, 'for update')) {
            $deleted = true;
            Issue::whereKey($this->a->id)->update(['deleted_at' => now()]);
        }
    });

    $result = $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);

    expect($deleted)->toBeTrue()
        ->and($result)->toMatchArray(['released' => true, 'moved' => 1])
        ->and(fixNames($b))->toBe(['1.1'])
        ->and(DB::table('issue_fix_versions')->where('issue_id', $this->a->id)->pluck('version_id')->all())->toBe([$this->v10->id])
        ->and($this->v10->fresh()->status)->toBe(VersionStatus::Released);
});

test('re-review 1: an issue deleted after the open set is read but before it is locked is skipped, not a 404', function () {
    // The window the fix closes: the open set is read without a lock, then locked by id. A delete that commits in between
    // must leave the issue out (the locking read sees deleted_at), not reach IssueService::save's 404.
    $b = makeIssue($this->web, $this->ann, ['title' => 'Open B', 'fix_versions' => ['1.0']]);
    $deleted = false;
    DB::listen(function ($query) use (&$deleted) {
        if (! $deleted && str_starts_with($query->sql, 'select `issues`.`id` from `issues`') && ! str_ends_with($query->sql, 'for update')) {
            $deleted = true;
            Issue::whereKey($this->a->id)->update(['deleted_at' => now()]);
        }
    });

    $result = $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);

    expect($deleted)->toBeTrue()
        ->and($result)->toMatchArray(['released' => true, 'moved' => 1, 'target' => '1.1'])
        ->and(fixNames($b))->toBe(['1.1'])
        ->and(DB::table('issue_fix_versions')->where('issue_id', $this->a->id)->pluck('version_id')->all())->toBe([$this->v10->id]);
});

test('re-review 1: a preview with today before the start date warns and writes nothing', function () {
    $this->svc->update($this->v10, $this->ann, ['start_date' => now()->addMonth()->toDateString()]);
    $before = attackSnapshot();

    $result = $this->svc->release($this->v10->fresh(), $this->ann, ['move_open_issues_to' => '1.1']);

    expect($result['released'])->toBeFalse()
        ->and(array_column($result['warnings'], 'code'))->toContain('release_date_before_start')
        ->and(attackSnapshot())->toBe($before);
    expect(fn () => $this->svc->release($this->v10->fresh(), $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]))
        ->toThrow(ValidationException::class, 'The release date must be on or after the start date.');
    expect(attackSnapshot())->toBe($before);
});
