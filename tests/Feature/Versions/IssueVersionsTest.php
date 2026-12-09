<?php

use App\Http\Resources\IssueResource;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\BulkCreateIssues;
use App\Mcp\Tools\BulkUpdateIssues;
use App\Mcp\Tools\CreateIssue;
use App\Mcp\Tools\UpdateIssue;
use App\Models\Activity;
use App\Models\Issue;
use App\Models\User;
use App\Models\Version;
use App\Models\WebhookDelivery;
use App\Services\IssueService;
use App\Services\VersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

// 8-R5, 8-R6: Fix/Affects versions on issues, through the shared input.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->svc = app(VersionService::class);
    $this->v10 = $this->svc->create($this->project, $this->ann, ['name' => '1.0']);
    $this->v11 = $this->svc->create($this->project, $this->ann, ['name' => '1.1']);
    $this->v20 = $this->svc->create($this->project, $this->ann, ['name' => '2.0']);
    $this->svc->create($this->ops, $this->ann, ['name' => '9.9']);
    $this->issues = app(IssueService::class);
});

test('create and update take names, ids, [] and null', function () {
    $issue = $this->issues->create($this->project, $this->ann, ['title' => 'x', 'fix_versions' => ['1.0', (string) $this->v11->id], 'affects_versions' => ['2.0']]);
    expect($issue->fixVersions()->orderBy('name')->pluck('name')->all())->toBe(['1.0', '1.1'])
        ->and($issue->affectsVersions()->pluck('name')->all())->toBe(['2.0']);

    $issue = $this->issues->update($issue, $this->ann, ['version' => 1, 'fix_versions' => ['1.1']]);
    expect($issue->fixVersions()->pluck('name')->all())->toBe(['1.1'])->and($issue->affectsVersions()->count())->toBe(1);

    $issue = $this->issues->update($issue, $this->ann, ['version' => 2, 'title' => 'y']);
    expect($issue->fixVersions()->count())->toBe(1);
    $issue = $this->issues->update($issue, $this->ann, ['version' => 3, 'fix_versions' => [], 'affects_versions' => null]);
    expect($issue->fixVersions()->count())->toBe(0)->and($issue->affectsVersions()->count())->toBe(0);
});

test('the activity row and one version bump', function () {
    $issue = makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0']]);
    $issue = $this->issues->update($issue, $this->ann, ['version' => 1, 'fix_versions' => ['1.1', '1.0']]);

    expect(Activity::where('action', 'updated')->sole()->changes)->toEqual(['fix_versions' => ['from' => '1.0', 'to' => '1.0, 1.1']])
        ->and($issue->fresh()->version)->toBe(2);
    // No change, no row, no bump.
    $this->issues->update($issue, $this->ann, ['version' => 2, 'fix_versions' => ['1.0', '1.1']]);
    expect(Activity::where('action', 'updated')->count())->toBe(1)->and($issue->fresh()->version)->toBe(2);
});

test('unknown and other projects\' versions are refused with this project\'s list; nothing is written', function () {
    $issue = makeIssue($this->project, $this->ann);

    expect(fn () => $this->issues->update($issue, $this->ann, ['version' => 1, 'fix_versions' => ['9.9']]))
        ->toThrow(ValidationException::class, 'Unknown versions: 9.9; versions in WEB: 1.0, 1.1, 2.0.');
    $theirs = Version::where('name', '9.9')->sole();
    expect(fn () => $this->issues->update($issue, $this->ann, ['version' => 1, 'affects_versions' => [(string) $theirs->id]]))->toThrow(ValidationException::class, 'Unknown versions');
    expect(fn () => $this->issues->create($this->project, $this->ann, ['title' => 'n', 'affects_versions' => ['nope']]))->toThrow(ValidationException::class, 'Unknown versions: nope');
    expect(Issue::count())->toBe(1)->and($issue->fresh()->version)->toBe(1);
});

test('an archived version is refused, kept on re-save, and allowed back by Undo', function () {
    $issue = makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0']]);
    $this->svc->update($this->v10, $this->ann, ['status' => 'archived']);
    $this->svc->update($this->v20, $this->ann, ['status' => 'archived']);

    expect(fn () => $this->issues->update($issue, $this->ann, ['version' => 1, 'fix_versions' => ['1.1', '2.0']]))
        ->toThrow(ValidationException::class, '2.0 is archived. Versions you can use: 1.1.');
    // Already on the issue: fine, as a re-save.
    $issue = $this->issues->update($issue, $this->ann, ['version' => 1, 'fix_versions' => ['1.0', '1.1']]);
    expect($issue->fixVersions()->count())->toBe(2);
    $issue = $this->issues->update($issue, $this->ann, ['version' => 2, 'fix_versions' => []]);
    // An Undo puts the archived one back.
    $issue = $this->issues->update($issue, $this->ann, ['version' => 3, 'fix_versions' => ['1.0']], 'undid');
    expect($issue->fixVersions()->pluck('name')->all())->toBe(['1.0']);
});

test('REST and MCP take the keys and IssueResource lists names', function () {
    apiAs($this->ann);
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'fix_versions' => ['1.0'], 'affects_versions' => ['1.1']])
        ->assertCreated()->assertJsonPath('data.fix_versions', ['1.0'])->assertJsonPath('data.affects_versions', ['1.1']);
    $this->patchJson('/api/v1/issues/WEB-1', ['version' => 1, 'fix_versions' => ['2.0']])->assertOk()->assertJsonPath('data.fix_versions', ['2.0']);
    $this->patchJson('/api/v1/issues/WEB-1', ['version' => 2, 'fix_versions' => ['9.9']])->assertUnprocessable()->assertJsonValidationErrors('fix_versions');
    $this->patchJson('/api/v1/issues/WEB-1', ['version' => 2, 'fix_versions' => array_fill(0, 21, '1.0')])->assertUnprocessable()->assertJsonValidationErrors('fix_versions');
    $this->getJson('/api/v1/issues/WEB-1')->assertJsonPath('data.fix_versions', ['2.0'])->assertJsonPath('data.version', 2);
    $this->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-1', 'version' => 2, 'affects_versions' => ['1.0']]]])->assertOk()->assertJsonPath('data.0.affects_versions', ['1.0']);

    PmServer::tool(CreateIssue::class, ['project' => 'WEB', 'title' => 'm', 'fix_versions' => ['1.1']])->assertOk()->assertSee('"fix_versions":["1.1"]');
    PmServer::tool(UpdateIssue::class, ['issue' => 'WEB-2', 'version' => 1, 'affects_versions' => ['2.0']])->assertOk()->assertSee('"affects_versions":["2.0"]');
});

test('IssueResource loads the lists in a constant number of queries', function () {
    $count = function (int $n) {
        Issue::query()->delete();
        foreach (range(1, $n) as $i) {
            makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0', '1.1'], 'affects_versions' => ['2.0']]);
        }
        $issues = Issue::with(IssueService::DISPLAY)->get();
        DB::enableQueryLog();
        DB::flushQueryLog();
        IssueResource::collection($issues)->resolve();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    expect($count(20))->toBe($count(1));
});

test('clone copies both lists', function () {
    $issue = makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0'], 'affects_versions' => ['1.1', '2.0']]);
    $clone = $this->issues->clone($issue, $this->ann);

    expect($clone->fixVersions()->pluck('name')->all())->toBe(['1.0'])->and($clone->affectsVersions()->orderBy('name')->pluck('name')->all())->toBe(['1.1', '2.0']);
});

test('the webhook issue payload carries both name lists', function () {
    Queue::fake();
    makeWebhook($this->project, $this->ann);
    makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0'], 'affects_versions' => ['1.1']]);

    $payload = WebhookDelivery::where('event', 'issue.created')->sole()->payload;
    expect($payload['issue']['fix_versions'])->toBe(['1.0'])->and($payload['issue']['affects_versions'])->toBe(['1.1']);
});

test('bulk REST and MCP store the lists; another project\'s version name or id refuses the batch and writes nothing', function () {
    apiAs($this->ann);
    $theirs = Version::where('name', '9.9')->sole();

    $this->postJson('/api/v1/projects/WEB/issues/bulk', ['issues' => [['title' => 'a', 'fix_versions' => ['1.0']], ['title' => 'b', 'affects_versions' => ['1.1', '2.0']]]])
        ->assertCreated()->assertJsonPath('data.0.fix_versions', ['1.0'])->assertJsonPath('data.1.affects_versions', ['1.1', '2.0']);
    expect(Issue::where('title', 'b')->sole()->affectsVersions()->pluck('name')->all())->toBe(['1.1', '2.0']);

    foreach (['9.9', (string) $theirs->id] as $ref) {
        $this->postJson('/api/v1/projects/WEB/issues/bulk', ['issues' => [['title' => 'c', 'fix_versions' => ['1.0']], ['title' => 'd', 'fix_versions' => [$ref]]]])->assertUnprocessable();
        $this->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-1', 'version' => 1, 'fix_versions' => ['2.0']], ['key' => 'WEB-2', 'version' => 1, 'affects_versions' => [$ref]]]])->assertUnprocessable();
        $this->patchJson('/api/v1/issues/WEB-1', ['version' => 1, 'fix_versions' => [$ref]])->assertUnprocessable();
    }
    expect(Issue::whereIn('title', ['c', 'd'])->count())->toBe(0)->and(Issue::where('title', 'a')->sole()->fixVersions()->pluck('name')->all())->toBe(['1.0']);

    PmServer::tool(BulkCreateIssues::class, ['project' => 'WEB', 'issues' => [['title' => 'm', 'fix_versions' => ['2.0']]]])->assertOk();
    expect(Issue::where('title', 'm')->sole()->fixVersions()->pluck('name')->all())->toBe(['2.0']);
    $m = Issue::where('title', 'm')->sole();
    PmServer::tool(BulkUpdateIssues::class, ['updates' => [['key' => $m->key, 'version' => $m->version, 'affects_versions' => ['1.1']]]])->assertOk();
    expect($m->affectsVersions()->pluck('name')->all())->toBe(['1.1']);
    PmServer::tool(BulkUpdateIssues::class, ['updates' => [['key' => $m->key, 'version' => $m->fresh()->version, 'affects_versions' => ['9.9']]]])->assertHasErrors();
    expect($m->affectsVersions()->pluck('name')->all())->toBe(['1.1']);
});

test('a save with fix_versions, and a create, lock the project row before the issue row', function () {
    $issue = makeIssue($this->project, $this->ann);
    $order = function (Closure $run) {
        $locks = [];
        DB::listen(function ($q) use (&$locks) {
            if (preg_match('/^select .* from `(projects|issues)` .*for update/i', $q->sql, $m)) {
                $locks[] = $m[1];
            }
        });
        $run();

        return $locks;
    };

    $locks = $order(fn () => $this->issues->update($issue, $this->ann, ['version' => 1, 'affects_versions' => ['1.0']]));
    expect(array_search('projects', $locks))->not->toBeFalse()->and(array_search('projects', $locks))->toBeLessThan(array_search('issues', $locks));
    $locks = $order(fn () => $this->issues->create($this->project, $this->ann, ['title' => 'n', 'fix_versions' => ['1.0']]));
    expect($locks[0])->toBe('projects');
});

test('names match through the column collation everywhere, and a version named like an id is found by name', function () {
    $this->svc->create($this->project, $this->ann, ['name' => 'Résumé']);
    $num = $this->svc->create($this->project, $this->ann, ['name' => (string) ($this->v10->id)]);

    $issue = $this->issues->create($this->project, $this->ann, ['title' => 'x', 'fix_versions' => ['resume', (string) $this->v10->id]]);
    expect($issue->fixVersions()->pluck('name')->all())->toEqualCanonicalizing(['Résumé', (string) $this->v10->id]);
    expect($this->svc->resolve($this->project, (string) $this->v10->id)->is($num))->toBeTrue()
        ->and($this->svc->resolve($this->project, 'resume')->name)->toBe('Résumé');
});
