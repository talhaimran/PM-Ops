<?php

use App\Enums\AgentLevel;
use App\Enums\ApprovalStatus;
use App\Enums\VersionStatus;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\ReleaseVersion;
use App\Models\Activity;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\VersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// 8-R9, 8-R11, 8-R12: the release preview and action, its webhook event and audit row.

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['name' => 'Ann Admin', 'email' => 'ann@example.com']);
    $this->project = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->svc = app(VersionService::class);
    $this->v10 = $this->svc->create($this->project, $this->ann, ['name' => '1.0', 'description' => 'Ask x@corp.example', 'release_date' => '2026-12-20']);
    $this->svc->create($this->project, $this->ann, ['name' => '2.0', 'release_date' => '2027-03-01']);
    $this->svc->create($this->project, $this->ann, ['name' => '1.1', 'release_date' => '2027-01-10']);
    $this->a = makeIssue($this->project, $this->ann, ['title' => 'Open', 'fix_versions' => ['1.0']]);
    $this->b = makeIssue($this->project, $this->ann, ['title' => 'Started', 'status' => 'In Progress', 'fix_versions' => ['1.0', '2.0']]);
    $this->c = makeIssue($this->project, $this->ann, ['title' => 'Finished', 'status' => 'Done', 'fix_versions' => ['1.0']]);
    $this->d = makeIssue($this->project, $this->ann, ['title' => 'Elsewhere', 'fix_versions' => ['1.1']]);
});

/** Fix version names per issue title, sorted. */
function fixVersionsByTitle(): array
{
    return Issue::with('fixVersions')->orderBy('id')->get()->mapWithKeys(fn ($i) => [$i->title => $i->fixVersions->pluck('name')->sort()->values()->all()])->all();
}

test('without confirm it previews and changes nothing', function (array $input) {
    $before = [fixVersionsByTitle(), Issue::orderBy('id')->pluck('version')->all(), Activity::count()];
    WebhookDelivery::query()->delete();

    $result = $this->svc->release($this->v10, $this->ann, $input);

    expect($result['released'])->toBeFalse()->and($result)->not->toHaveKey('moved')
        ->and($result['preview'])->toMatchArray(['open' => 2, 'resolved' => 1, 'categories' => ['todo' => 1, 'in_progress' => 1, 'done' => 1], 'suggested_target' => '1.1', 'targets' => ['1.1', '2.0']])
        ->and($result['warnings'])->toBe([['code' => 'open_issues', 'message' => '2 issues are still open.', 'count' => 2]])
        ->and($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased)
        ->and([fixVersionsByTitle(), Issue::orderBy('id')->pluck('version')->all(), Activity::count()])->toBe($before)
        ->and(AuditLog::where('action', 'version.released')->count())->toBe(0)
        ->and(WebhookDelivery::count())->toBe(0);
})->with([
    'no confirm' => [['move_open_issues_to' => '1.1']],
    'confirm false' => [['move_open_issues_to' => '1.1', 'confirm' => false]],
    'nothing' => [[]],
]);

test('the suggested target is the next unreleased version by release date, then lowest id; null without one', function () {
    expect($this->svc->release($this->v10, $this->ann, [])['preview']['suggested_target'])->toBe('1.1');

    // Same date as 1.1 but made later: 1.1 still wins. An earlier-dated one is never "next".
    $this->svc->create($this->project, $this->ann, ['name' => '1.1b', 'release_date' => '2027-01-10']);
    $this->svc->create($this->project, $this->ann, ['name' => '0.9', 'release_date' => '2026-11-01']);
    expect($this->svc->release($this->v10, $this->ann, [])['preview']['suggested_target'])->toBe('1.1');

    $last = $this->svc->resolve($this->project, '2.0');
    expect($this->svc->release($last, $this->ann, [])['preview']['suggested_target'])->toBeNull();
});

test('release moves only the open issues to the target, each with its own activity row and version bump', function () {
    $versions = Issue::orderBy('id')->pluck('version', 'title');
    $this->travelTo('2026-12-18 10:00:00');

    $result = $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);

    expect($result)->toMatchArray(['released' => true, 'moved' => 2, 'target' => '1.1'])->not->toHaveKey('preview')
        ->and($result['warnings'][0]['code'])->toBe('open_issues')
        ->and(fixVersionsByTitle())->toBe(['Open' => ['1.1'], 'Started' => ['1.1', '2.0'], 'Finished' => ['1.0'], 'Elsewhere' => ['1.1']]);
    $now = Issue::orderBy('id')->pluck('version', 'title');
    expect($now['Open'])->toBe($versions['Open'] + 1)->and($now['Started'])->toBe($versions['Started'] + 1)
        ->and($now['Finished'])->toBe($versions['Finished'])->and($now['Elsewhere'])->toBe($versions['Elsewhere']);

    $moves = Activity::where('action', 'updated')->whereIn('issue_id', [$this->a->id, $this->b->id, $this->c->id])->get();
    expect($moves)->toHaveCount(2)
        ->and($moves->firstWhere('issue_id', $this->b->id)->changes)->toEqual(['fix_versions' => ['from' => '1.0, 2.0', 'to' => '1.1, 2.0']]);
    // Status and resolution untouched.
    expect(Issue::with('status')->orderBy('id')->get()->map(fn ($i) => [$i->status->name, $i->resolution?->value])->all())
        ->toBe([['To Do', null], ['In Progress', null], ['Done', 'done'], ['To Do', null]]);

    $v = $this->v10->fresh();
    expect($v->status)->toBe(VersionStatus::Released)->and($v->released_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
        ->and($v->release_date->toDateString())->toBe('2026-12-18');
    $audit = AuditLog::where('action', 'version.released')->sole();
    expect($audit->metadata)->toMatchArray(['project' => 'WEB', 'name' => '1.0', 'moved' => 2, 'target' => '1.1']);
});

test('none or no target leaves open issues on the released version; a given release date is kept', function (array $input) {
    $result = $this->svc->release($this->v10, $this->ann, [...$input, 'release_date' => '2026-12-01', 'confirm' => true]);

    expect($result['moved'])->toBe(0)
        ->and(fixVersionsByTitle()['Open'])->toBe(['1.0'])
        ->and($this->v10->fresh()->release_date->toDateString())->toBe('2026-12-01')
        ->and(AuditLog::where('action', 'version.released')->sole()->metadata)->toMatchArray(['moved' => 0, 'target' => null]);
})->with([
    'none' => [['move_open_issues_to' => 'None']],
    'absent' => [[]],
]);

test('a target that is not another unreleased version of this project is refused with the targets, and nothing changes', function (Closure $target) {
    $ref = $target($this);
    $before = [fixVersionsByTitle(), AuditLog::where('action', 'version.released')->count()];

    try {
        $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => $ref, 'confirm' => true]);
        $this->fail('Expected a refusal');
    } catch (ValidationException $e) {
        $message = $e->errors()['move_open_issues_to'][0];
        expect($message)->toStartWith("\"{$ref}\" is not an unreleased version of WEB")
            ->and(Str::after($message, 'Targets:'))->toStartWith(' none, 1.1')->not->toContain('OPS-only');
    }

    expect($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased)
        ->and([fixVersionsByTitle(), AuditLog::where('action', 'version.released')->count()])->toBe($before);
})->with([
    'archived' => [fn ($t) => tap('2.0', fn () => $t->svc->update($t->svc->resolve($t->project, '2.0'), $t->ann, ['status' => 'archived']))],
    'released' => [fn ($t) => tap('0.9', fn () => $t->svc->release($t->svc->create($t->project, $t->ann, ['name' => '0.9']), $t->ann, ['confirm' => true]))],
    'itself' => [fn ($t) => '1.0'],
    'itself by id' => [fn ($t) => (string) $t->v10->id],
    "another project's name" => [fn ($t) => tap('OPS-only', fn () => $t->svc->create($t->ops, $t->ann, ['name' => 'OPS-only']))],
    "another project's id" => [fn ($t) => (string) $t->svc->create($t->ops, $t->ann, ['name' => 'OPS-only'])->id],
    'unknown' => [fn ($t) => 'nope'],
]);

test('only an unreleased version can be released: a second release says 1.0 is released', function () {
    $this->svc->release($this->v10, $this->ann, ['confirm' => true]);

    expect(fn () => $this->svc->release($this->v10->fresh(), $this->ann, ['confirm' => true]))->toThrow(ValidationException::class, '1.0 is released')
        ->and(fn () => $this->svc->release($this->v10->fresh(), $this->ann, []))->toThrow(ValidationException::class, '1.0 is released');
    $archived = $this->svc->update($this->svc->resolve($this->project, '2.0'), $this->ann, ['status' => 'archived']);
    expect(fn () => $this->svc->release($archived, $this->ann, ['confirm' => true]))->toThrow(ValidationException::class, '2.0 is archived');
    expect(AuditLog::where('action', 'version.released')->count())->toBe(1);
});

test('a preview never fails on the date order: it warns; the release itself is refused', function () {
    $this->travelTo('2026-12-01 10:00:00');
    $this->svc->update($this->v10, $this->ann, ['start_date' => '2026-12-10']);

    $preview = $this->svc->release($this->v10->fresh(), $this->ann, []);
    expect($preview['released'])->toBeFalse()
        ->and(array_column($preview['warnings'], 'message', 'code'))->toMatchArray(['release_date_before_start' => 'The release date must be on or after the start date.'])
        ->and(fn () => $this->svc->release($this->v10->fresh(), $this->ann, ['confirm' => true]))->toThrow(ValidationException::class, 'The release date must be on or after the start date.')
        ->and(array_column($this->svc->release($this->v10->fresh(), $this->ann, ['release_date' => '2026-12-10'])['warnings'], 'code'))->not->toContain('release_date_before_start');
    expect($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased);
});

test('the release date can not be before the start date', function () {
    $this->svc->update($this->v10, $this->ann, ['start_date' => '2026-12-10']);

    expect(fn () => $this->svc->release($this->v10->fresh(), $this->ann, ['release_date' => '2026-12-01', 'confirm' => true]))
        ->toThrow(ValidationException::class, 'The release date must be on or after the start date.');
    expect($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased);
});

test("an agent's pending Done request stays pending and Done issues are untouched", function () {
    [, $plain] = makeAgent($this->ann, AgentLevel::Write);
    asToken($plain)->postJson('/api/v1/issues/WEB-1/move', ['status' => 'Done'])->assertStatus(202);
    $request = ApprovalRequest::sole();

    $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);

    expect($request->fresh()->status)->toBe(ApprovalStatus::Pending)
        ->and($this->a->fresh()->status->name)->toBe('To Do')
        ->and(fixVersionsByTitle()['Open'])->toBe(['1.1'])
        ->and(ApprovalRequest::count())->toBe(1);
});

test('version.released: one delivery row per subscribed webhook with the 8-R11 payload; the filter is ignored', function () {
    $all = makeWebhook($this->project, $this->ann)['webhook'];
    $bugsOnly = makeWebhook($this->project, $this->ann, ['events' => ['version.released'], 'filter' => ['type' => 'bug']])['webhook'];
    $other = makeWebhook($this->project, $this->ann, ['events' => ['issue.created']])['webhook'];
    WebhookDelivery::query()->delete();
    $this->travelTo('2026-12-18 10:00:00');

    $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);

    $rows = WebhookDelivery::where('event', 'version.released')->get();
    expect($rows->pluck('webhook_id')->sort()->values()->all())->toBe([$all->id, $bugsOnly->id])
        ->and(WebhookDelivery::where('webhook_id', $other->id)->count())->toBe(0);
    $payload = $rows->first()->payload;
    expect($payload['version'])->toEqual([
        'name' => '1.0', 'description' => 'Ask [email]', 'status' => 'released', 'start_date' => null, 'release_date' => '2026-12-18',
        'released_at' => '2026-12-18T10:00:00+00:00', 'issues' => ['total' => 1, 'resolved' => 1, 'open' => 0], 'open_issues_moved_to' => '1.1',
    ])
        ->and($payload['changes'])->toEqual(['status' => ['from' => 'unreleased', 'to' => 'released']])
        ->and($payload['issue'])->toBeNull()
        ->and($payload['actor']['name'])->toBe('Ann Admin');
    $json = json_encode($payload);
    expect($json)->not->toContain('WEB-')->not->toContain('@')->not->toContain('release_notes');
    // The moved issues send their own issue.updated events.
    expect(WebhookDelivery::where('webhook_id', $all->id)->where('event', 'issue.updated')->count())->toBe(2);
});

test('no version.released row and no audit row when the release rolls back', function () {
    makeWebhook($this->project, $this->ann);
    WebhookDelivery::query()->delete();

    try {
        DB::transaction(function () {
            $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => '1.1', 'confirm' => true]);
            throw new RuntimeException('later failure');
        });
    } catch (RuntimeException) {
    }

    expect(WebhookDelivery::count())->toBe(0)->and(AuditLog::where('action', 'version.released')->count())->toBe(0)
        ->and($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased)->and(fixVersionsByTitle()['Open'])->toBe(['1.0']);
    Queue::assertNothingPushed();
});

test('REST: preview without confirm, release with it; an agent at write level acts as itself', function () {
    [$agent, $plain] = makeAgent($this->ann, AgentLevel::Write, ['WEB']);

    asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.0/release', ['move_open_issues_to' => '1.1'])->assertOk()
        ->assertJsonPath('data.status', 'unreleased')->assertJsonPath('meta.released', false)
        ->assertJsonPath('meta.preview.open', 2)->assertJsonPath('meta.preview.suggested_target', '1.1')
        ->assertJsonPath('meta.warnings.0.code', 'open_issues');
    expect($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased);

    asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.0/release', ['move_open_issues_to' => '1.1', 'confirm' => true])->assertOk()
        ->assertJsonPath('data.status', 'released')->assertJsonPath('meta.released', true)->assertJsonPath('meta.moved', 2)
        ->assertJsonPath('data.issues', ['total' => 1, 'open' => 0, 'resolved' => 1, 'done' => 1]);
    $moves = Activity::where('action', 'updated')->whereIn('issue_id', [$this->a->id, $this->b->id])->get();
    expect($moves)->toHaveCount(2)->and($moves->pluck('via')->unique()->all())->toBe(['api'])->and($moves->pluck('agent_id')->unique()->all())->toBe([$agent->id]);

    asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.0/release', ['confirm' => true])->assertUnprocessable()
        ->assertJsonPath('errors.version.0', fn ($m) => str_starts_with($m, '1.0 is released'));
    asToken($plain)->postJson('/api/v1/projects/WEB/versions/1.1/release', ['move_open_issues_to' => 'nope', 'confirm' => true])->assertUnprocessable()
        ->assertJsonValidationErrors('move_open_issues_to');
    asToken($plain)->postJson('/api/v1/projects/WEB/versions/9.9/release', ['confirm' => true])->assertNotFound();
});

test('MCP release_version: preview, then release', function () {
    apiAs($this->ann);

    PmServer::tool(ReleaseVersion::class, ['project' => 'WEB', 'version' => '1.0', 'move_open_issues_to' => '1.1'])->assertOk()
        ->assertSee('Preview only')->assertSee('"suggested_target":"1.1"');
    expect($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased);

    PmServer::tool(ReleaseVersion::class, ['project' => 'WEB', 'version' => '1.0', 'move_open_issues_to' => '1.1', 'confirm' => true])->assertOk()
        ->assertSee('Released 1.0; 2 open issues moved to 1.1.')->assertSee('"status":"released"');
    PmServer::tool(ReleaseVersion::class, ['project' => 'WEB', 'version' => '1.0', 'confirm' => true])->assertHasErrors(['1.0 is released']);
    expect(fixVersionsByTitle()['Open'])->toBe(['1.1']);
});
