<?php

use App\Models\DevLink;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Spec 7.14 (owner decision): a PR's check status comes from GitHub's check_run and status events; no API call.

beforeEach(function () {
    Http::preventStrayRequests();
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->c = makeGithubConnection($this->project);
    $this->sha = sha1('head');
    $this->row = DevLink::create(['issue_id' => makeIssue($this->project, $this->ann)->id, 'github_connection_id' => $this->c->id, 'type' => 'pr',
        'external_id' => 'acme/web#12', 'title' => 'PR', 'state' => 'open', 'sha' => $this->sha, 'url' => 'https://github.com/acme/web/pull/12']);
    // A check run event: [id, name, status, conclusion].
    $this->run = fn (int $id, string $name, string $status, ?string $conclusion = null, ?string $sha = null) => githubPost($this->c, 'check_run', ['action' => 'x', 'check_run' => [
        'id' => $id, 'name' => $name, 'head_sha' => $sha ?? $this->sha, 'status' => $status, 'conclusion' => $conclusion, 'app' => ['id' => 15368],
    ]])->assertOk();
    $this->status = fn (string $context, string $state, string $at = '2026-12-08T10:00:00Z') => githubPost($this->c, 'status', [
        'sha' => $this->sha, 'context' => $context, 'state' => $state, 'updated_at' => $at,
    ])->assertOk();
});

test('the aggregation table', function (array $runs, array $statuses, ?string $expected) {
    foreach ($runs as $i => [$status, $conclusion]) {
        ($this->run)($i + 1, "job {$i}", $status, $conclusion);
    }
    foreach ($statuses as $i => $state) {
        ($this->status)("ci/{$i}", $state);
    }

    expect($this->row->fresh()->check_status)->toBe($expected);
    Http::assertNothingSent();
})->with([
    'a failure' => [[['completed', 'success'], ['completed', 'failure']], [], 'failing'],
    'a cancellation' => [[['completed', 'cancelled']], [], 'failing'],
    'a timeout' => [[['completed', 'timed_out']], [], 'failing'],
    'action required' => [[['completed', 'action_required']], [], 'failing'],
    'a startup failure' => [[['completed', 'startup_failure']], [], 'failing'],
    // PR 80 review: GitHub doesn't count a stale run as passing, and won't re-run it on its own.
    'only stale' => [[['completed', 'stale']], [], 'failing'],
    'stale beside a success' => [[['completed', 'success'], ['completed', 'stale']], [], 'failing'],
    'an error status' => [[['completed', 'success']], ['error'], 'failing'],
    'a failure status beats a running job' => [[['in_progress', null]], ['failure'], 'failing'],
    'queued' => [[['queued', null], ['completed', 'success']], [], 'pending'],
    'requested and waiting' => [[['requested', null], ['waiting', null]], [], 'pending'],
    'a pending status' => [[], ['pending', 'success'], 'pending'],
    'all success' => [[['completed', 'success'], ['completed', 'skipped']], ['success'], 'passing'],
    'only neutral and skipped' => [[['completed', 'neutral'], ['completed', 'skipped']], [], null],
    'none' => [[], [], null],
]);

test('a late in_progress for a completed run never brings it back to pending', function () {
    ($this->run)(1, 'build', 'completed', 'success');
    ($this->run)(1, 'build', 'in_progress');
    ($this->run)(1, 'build', 'queued');

    expect($this->row->fresh())->check_status->toBe('passing')->checks->toHaveCount(1);
});

test('a re-run (a newer run id with the same name) replaces the old result; an older run\'s late event doesn\'t', function () {
    ($this->run)(1, 'build', 'completed', 'failure');
    ($this->run)(2, 'build', 'queued');
    expect($this->row->fresh()->check_status)->toBe('pending');

    ($this->run)(2, 'build', 'completed', 'success');
    ($this->run)(1, 'build', 'completed', 'failure');
    expect($this->row->fresh())->check_status->toBe('passing')->checks->toHaveCount(1);
});

test('a status keeps the newest by updated_at', function () {
    ($this->status)('ci/build', 'success', '2026-12-08T10:05:00Z');
    ($this->status)('ci/build', 'pending', '2026-12-08T10:00:00Z');
    expect($this->row->fresh()->check_status)->toBe('passing');

    ($this->status)('ci/build', 'failure', '2026-12-08T10:06:00Z');
    expect($this->row->fresh()->check_status)->toBe('failing');
});

test('check suites are ignored (their runs carry the results)', function () {
    githubPost($this->c, 'check_suite', ['action' => 'requested', 'check_suite' => ['id' => 5, 'head_sha' => $this->sha, 'status' => 'queued', 'conclusion' => null]])->assertOk();

    expect($this->row->fresh())->check_status->toBeNull()->checks->toBeNull();
});

test('a synchronize (new head) clears checks and check_status', function () {
    ($this->run)(1, 'build', 'completed', 'failure');
    githubPost($this->c, 'pull_request', ['action' => 'synchronize', 'pull_request' => [
        'number' => 12, 'title' => 'WEB-1', 'state' => 'open', 'draft' => false, 'merged' => false,
        'head' => ['ref' => 'x', 'sha' => sha1('new')], 'updated_at' => '2026-12-08T11:00:00Z',
    ]])->assertOk();

    expect($this->row->fresh())->check_status->toBeNull()->checks->toBeNull()->sha->toBe(sha1('new'));
});

test('a check event for a sha with no open or draft PR row, or a bad sha, changes nothing', function () {
    ($this->run)(1, 'build', 'completed', 'failure', sha1('other'));
    githubPost($this->c, 'check_run', ['check_run' => ['id' => 2, 'name' => 'x', 'head_sha' => 'nope', 'status' => 'completed', 'conclusion' => 'failure']])->assertOk();
    $this->row->update(['state' => 'merged']);
    ($this->run)(3, 'build', 'completed', 'failure');

    expect($this->row->fresh())->check_status->toBeNull()->checks->toBeNull();
});

test('another project\'s or workspace\'s connection with the same repo and sha can\'t touch these rows', function () {
    $ops = makeGithubConnection(makeProject($this->ann, 'OPS'), 'acme/web');
    $bob = User::factory()->create();
    makeWorkspace($bob, 'bravo');
    $other = makeGithubConnection(makeProject($bob, 'WEB'), 'acme/web');

    foreach ([$ops, $other] as $connection) {
        githubPost($connection, 'check_run', ['check_run' => ['id' => 9, 'name' => 'x', 'head_sha' => $this->sha, 'status' => 'completed', 'conclusion' => 'failure']])->assertOk();
    }
    expect($this->row->fresh())->check_status->toBeNull()->checks->toBeNull();
});

test('at most 100 checks per row; the rest are ignored', function () {
    foreach (range(1, 100) as $i) {
        ($this->run)($i, "job {$i}", 'completed', 'success');
    }
    ($this->run)(101, 'job 101', 'completed', 'failure');

    expect($this->row->fresh())->checks->toHaveCount(100)->check_status->toBe('passing');
});

test('malformed check payloads never 500 and change nothing', function (array $payload) {
    expect(githubPost($this->c, $payload[0], $payload[1])->getStatusCode())->toBeLessThan(500)
        ->and($this->row->fresh()->checks)->toBeNull();
})->with([
    'run without id' => [['check_run', ['check_run' => ['head_sha' => sha1('head'), 'status' => 'completed', 'conclusion' => 'failure']]]],
    'run with an array status' => [['check_run', ['check_run' => ['id' => 1, 'name' => 'x', 'head_sha' => sha1('head'), 'status' => ['x']]]]],
    'status without context' => [['status', ['sha' => sha1('head'), 'state' => 'failure']]],
    'status with an unknown state' => [['status', ['sha' => sha1('head'), 'context' => 'x', 'state' => 'exploded']]],
]);

test('a check run with an unknown status or conclusion (e.g. 10 KB) is ignored: no entry, no cap slot', function () {
    ($this->run)(1, 'build', 'completed', str_repeat('x', 10240));
    ($this->run)(2, 'lint', 'exploded');
    ($this->run)(3, 'test', 'queued', 'success');

    expect($this->row->fresh())->checks->toBeNull()->check_status->toBeNull()
        ->and(strlen((string) DB::table('dev_links')->where('id', $this->row->id)->value('checks')))->toBeLessThan(100);
});
