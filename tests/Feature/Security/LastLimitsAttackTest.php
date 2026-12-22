<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Enums\StatusCategory;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\Activity;
use App\Models\Issue;
use App\Models\IssueStatusHistory;
use App\Models\Status;
use App\Models\User;
use App\Services\CurrentWorkspace;
use App\Services\CustomFieldService;
use App\Services\FieldValueService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\ReportService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * Step 11 cleanup PR D (review): the Undo kept after a mid-batch refusal covers only what was applied and is only its
 * maker's; MCP refuses a suspended workspace in one shape that says nothing about the target; a deleted status keeps every
 * issue counted once and never as done; a filtered value load never reaches a full reader; a clone keeps the agent rules.
 */

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    foreach (['One', 'Two', 'Three'] as $title) {
        makeIssue($this->web, $this->ann, ['title' => $title]);
    }
    makeIssue($this->ops, $this->ann, ['title' => 'Server']);

    // Lands $change with the $n-th activity row written from now on, inside that write.
    $this->landAt = function (int $n, Closure $change) {
        Event::listen('eloquent.created: '.Activity::class, function () use (&$n, $change) {
            --$n === 0 && $change();
        });
    };
    $this->bulk = function (User $as, string $action, array $data) {
        $this->flushSession();

        return $this->actingAs($as)->from(w('/search'))->post(w("/bulk-edit/{$action}"), $data);
    };
    $this->items = fn (array $keys) => array_map(fn ($key) => ['key' => $key, 'version' => 1], $keys);
    $this->mcp = fn (string $token, string $tool, array $args) => asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]]);
    $this->suspend = fn (bool $on = true) => DB::table('workspaces')->where('id', $this->ws->id)->update(['suspended_at' => $on ? now() : null]);
});

test('D1: an archive partway refuses only its own project; the Undo holds exactly the applied items', function () {
    ($this->landAt)(2, fn () => DB::table('projects')->where('id', $this->web->id)->update(['archived_at' => now()]));

    $response = ($this->bulk)($this->ann, 'apply', ['items' => ($this->items)(['WEB-1', 'WEB-2', 'WEB-3', 'OPS-1']), 'changes' => ['priority' => 'high']]);

    $response->assertSessionHas('warning', 'WEB is archived. Restore it to make changes.');
    $result = session('bulk')['result'];
    $token = Crypt::decrypt(session('undo')['data']['token']);
    expect($result['applied'])->toBe(['WEB-1', 'WEB-2', 'OPS-1'])
        ->and(array_column($result['skipped'], 'key'))->toBe(['WEB-3'])
        ->and(array_column($token['items'], 'key'))->toBe($result['applied'])
        ->and($token['restore'])->toBe([])
        ->and(session('undo')['message'])->toBe('Changed priority on 3 issues')
        ->and(Issue::where('priority', 'high')->count())->toBe(3);
});

test('D1: a batch refused on its first item offers no Undo', function () {
    $armed = true;
    Event::listen(TransactionBeginning::class, function () use (&$armed) {
        $armed && ! ($armed = false) && ($this->suspend)();
    });
    $response = ($this->bulk)($this->ann, 'apply', ['items' => ($this->items)(['WEB-1', 'WEB-2']), 'changes' => ['delete' => true]]);

    $response->assertSessionHas('warning', EnsureWorkspaceWritable::MESSAGES['suspended'])->assertSessionMissing('undo');
    expect(session('bulk')['result']['applied'])->toBe([])->and(Issue::count())->toBe(4);
});

test('D1: the Undo of a refused batch works for nobody else and in no other workspace', function () {
    $bob = addMember($this->web, User::factory()->create(), ProjectRole::Admin);
    ($this->landAt)(1, $this->suspend);
    ($this->bulk)($this->ann, 'apply', ['items' => ($this->items)(['WEB-1', 'WEB-2']), 'changes' => ['delete' => true]]);
    $token = session('undo')['data']['token'];
    ($this->suspend)(false);
    app()->forgetInstance(CurrentWorkspace::class);
    useWorkspace($this->ws);

    ($this->bulk)($bob, 'undo', ['token' => $token])->assertSessionHasErrors('undo');
    $other = makeWorkspace($this->ann, 'rival');
    ($this->bulk)($this->ann, 'undo', ['token' => $token])->assertSessionHasErrors('undo');
    expect(Issue::onlyTrashed()->count())->toBe(1);

    useWorkspace($this->ws, $this->ann);
    ($this->bulk)($this->ann, 'undo', ['token' => $token])->assertSessionHasNoErrors();
    expect(Issue::onlyTrashed()->count())->toBe(0)->and($other->id)->not->toBe($this->ws->id);
});

test('D4: the up-front and the under-lock refusal are the same answer, and say nothing about the target', function () {
    [, $token] = makeAgent($this->ann, AgentLevel::Delete, ['WEB']);
    $calls = [
        ['add_comment', ['issue' => 'WEB-1', 'body' => 'x']],
        ['link_issues', ['from' => 'WEB-1', 'type' => 'blocks', 'to' => 'WEB-2']],
        ['delete_issue', ['issue' => 'WEB-1', 'confirm' => true]],
    ];
    $armed = false;
    Event::listen(TransactionBeginning::class, function () use (&$armed) {
        $armed && ! ($armed = false) && ($this->suspend)();
    });
    $expected = ['content' => [['type' => 'text', 'text' => EnsureWorkspaceWritable::toolText(['error' => 'workspace_suspended', 'message' => EnsureWorkspaceWritable::MESSAGES['suspended']])]], 'isError' => true];

    foreach ($calls as [$tool, $args]) {
        $armed = true;
        $late = ($this->mcp)($token, $tool, $args)->assertOk()->json();
        expect($armed)->toBeFalse();
        // The refusal rolled back the transaction the suspension landed in, so set it again.
        ($this->suspend)();
        $upFront = ($this->mcp)($token, $tool, $args)->assertOk()->json();
        expect($late)->toEqual($upFront)->and($upFront['id'])->toBe(7)->and($upFront['result'])->toMatchArray($expected);
        ($this->suspend)(false);
    }

    // An issue outside the token's projects, one that doesn't exist and bad input read the same while suspended.
    ($this->suspend)();
    foreach (['OPS-1', 'WEB-999', 'nonsense'] as $key) {
        expect(($this->mcp)($token, 'add_comment', ['issue' => $key, 'body' => 'x'])->json('result'))->toMatchArray($expected);
    }
    // Reads still answer.
    expect(($this->mcp)($token, 'get_issue', ['issue' => 'WEB-1'])->json('result.isError'))->not->toBeTrue();
});

test('D4: a REST or web refusal under the lock carries no MCP text', function () {
    [, $token] = makeAgent($this->ann, AgentLevel::Write);
    $armed = true;
    Event::listen(TransactionBeginning::class, function () use (&$armed) {
        $armed && ! ($armed = false) && ($this->suspend)();
    });
    asToken($token)->postJson('/api/v1/issues/WEB-1/comments', ['body' => 'x'])->assertForbidden()
        ->assertExactJson(['error' => 'workspace_suspended', 'message' => EnsureWorkspaceWritable::MESSAGES['suspended']]);
});

test('D5: with deleted statuses every issue is still counted once a day, never as done unless it was, under unique names', function () {
    $make = fn (string $name, StatusCategory $category) => Status::create(['workspace_id' => $this->ws->id, 'name' => $name, 'category' => $category, 'color' => 'coral']);
    $gone = [$make('Parked', StatusCategory::ToDo), $make('Doing', StatusCategory::InProgress), $make('Checking', StatusCategory::InProgress)];
    foreach ([1, 2, 3] as $i => $n) {
        $issue = Issue::where('project_id', $this->web->id)->where('number', $n)->sole();
        IssueStatusHistory::where('issue_id', $issue->id)->update(['to_status_id' => $gone[$i]->id, 'to_category' => $gone[$i]->category->value]);
    }
    collect($gone)->each->delete();
    // Live statuses squatting on the made-up names, the suffixed one too.
    foreach (['Deleted status (In progress)', 'Deleted status (In progress) *'] as $i => $name) {
        IssueStatusHistory::forceCreate(['issue_id' => makeIssue($this->web, $this->ann)->id, 'to_status_id' => $make($name, StatusCategory::InProgress)->id, 'to_category' => 'in_progress', 'via' => 'web', 'created_at' => now()->addSecond()]);
    }
    $this->travel(1)->minutes();

    $report = app(ReportService::class)->report($this->web, $this->ann, 'cumulative_flow', []);
    $names = array_column($report['series'], 'name');
    $last = fn (array $s) => end($s['points'])['y'];
    expect($names)->toBe(array_unique($names))
        ->and($names)->toContain('Deleted status (To do)', 'Deleted status (In progress) * *')
        ->and(collect($report['series'])->sum($last))->toEqual(5)
        ->and(collect($report['series'])->where('category', 'done')->sum($last))->toEqual(0)
        ->and(collect(end($report['rows']))->except('date')->sum())->toEqual(5)
        ->and(array_keys($report['rows'][0]))->toBe(['date', ...$names]);

    // A category this version doesn't know is left out, not taken for done.
    IssueStatusHistory::whereNull('to_status_id')->where('to_category', 'to_do')->update(['to_category' => 'mystery']);
    $report = app(ReportService::class)->report($this->web, $this->ann, 'cumulative_flow', []);
    expect(collect($report['series'])->sum($last))->toEqual(4)
        ->and(collect($report['series'])->where('category', 'done')->sum($last))->toEqual(0);
});

test('D6: an agent can\'t clone into Done where the first status is Done, with or without sub-tasks', function () {
    [, $token] = makeAgent($this->ann, AgentLevel::Write);
    makeIssue($this->web, $this->ann, ['title' => 'Sub', 'type' => 'Sub-task', 'parent' => 'WEB-1']);
    $done = $this->web->statuses()->get()->first->isDone();
    // Only the Done column is left on the board.
    DB::table('column_statuses')->whereIn('column_id', $this->web->columns()->pluck('id'))->where('status_id', '!=', $done->id)->delete();
    $before = Issue::count();

    asToken($token)->postJson('/api/v1/issues/WEB-1/clone', ['subtasks' => true])->assertStatus(422)->assertJsonValidationErrors('status');
    expect(Issue::count())->toBe($before);
});

test('D7: after a filtered load, full readers (clone, export, present) still see every value', function () {
    foreach (['Alpha', 'Beta'] as $name) {
        app(CustomFieldService::class)->create($this->ws, $this->ann, ['name' => $name, 'type' => 'number', 'confirm' => true]);
    }
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'task')->sole(), $this->ann, [['field' => 'alpha', 'on_card' => true], ['field' => 'beta']]);
    $issue = app(IssueService::class)->create($this->web, $this->ann, ['title' => 'Valued', 'custom_fields' => ['alpha' => 1, 'beta' => 2]]);
    $values = app(FieldValueService::class);
    $alpha = $this->ws->customFields()->where('key', 'alpha')->value('id');
    $partial = function () use ($issue, $values, $alpha) {
        $fresh = Issue::with('project')->findOrFail($issue->id);
        $values->loadFor([$fresh], [$alpha]);

        return $fresh;
    };

    expect($values->present($partial()))->toEqual(['alpha' => 1, 'beta' => 2])
        ->and($values->present($partial(), asLoaded: true))->toEqual(['alpha' => 1])
        ->and(array_keys($values->input($partial(), onType: true)))->toEqual(['alpha', 'beta'])
        ->and($values->all($partial()))->toEqual(['alpha' => 1, 'beta' => 2]);
    // Loading nothing counts as filtered too.
    $none = Issue::with('project')->findOrFail($issue->id);
    $values->loadFor([$none], []);
    expect($values->present($none))->toEqual(['alpha' => 1, 'beta' => 2]);
});
