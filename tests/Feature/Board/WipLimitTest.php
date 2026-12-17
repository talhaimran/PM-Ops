<?php

use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\BulkUpdateIssues;
use App\Mcp\Tools\CreateColumn;
use App\Mcp\Tools\MoveIssue;
use App\Mcp\Tools\UpdateColumn;
use App\Mcp\Tools\UpdateIssue;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\Column;
use App\Models\ColumnWipLimit;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\BoardService;
use App\Services\BulkEditService;
use App\Services\ColumnService;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\ProjectService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// 10-R10, Review Focus 4: a WIP limit warns on every move path and never blocks; Undo and approvals neither ask nor warn.

beforeEach(function () {
    $this->ann = User::factory()->create(['name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->review = Column::where('project_id', $this->web->id)->where('name', 'In Review')->sole();
    app(BoardService::class)->setWipLimit($this->review, $this->ann, 2);
    // Two in review (at the limit), WEB-3 and WEB-4 waiting in To Do.
    foreach (range(1, 4) as $n) {
        makeIssue($this->web, $this->ann, ['title' => "Card {$n}", ...($n <= 2 ? ['status' => 'In Review'] : [])]);
    }
    $this->status = fn (string $key) => app(IssueService::class)->resolve($this->ann, $key)->status->name;
});

test('setWipLimit stores, changes and clears the limit, audited as a planning change with the column name', function () {
    $board = app(BoardService::class);
    $board->setWipLimit($this->review, $this->ann, 3);
    $board->setWipLimit($this->review, $this->ann, 3);
    $board->setWipLimit($this->review, $this->ann, null);

    expect($this->review->wipLimit()->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'project.planning_changed')->pluck('metadata')->all())->toEqual([
            ['wip_limit' => ['column' => 'In Review', 'from' => null, 'to' => 2]],
            ['wip_limit' => ['column' => 'In Review', 'from' => 2, 'to' => 3]],
            ['wip_limit' => ['column' => 'In Review', 'from' => 3, 'to' => null]],
        ]);
});

test('web: project Admins set it from the board; Members and Viewers are refused; 1 to 999', function () {
    $mia = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    $url = w("/projects/WEB/columns/{$this->review->id}/wip-limit");

    $this->actingAs($mia)->put($url, ['limit' => 5])->assertForbidden();
    $this->actingAs($this->ann)->put($url, ['limit' => 0])->assertSessionHasErrors(['limit' => 'A WIP limit is 1 to 999 issues. Leave it empty for none.']);
    $this->actingAs($this->ann)->put($url, ['limit' => 1000])->assertSessionHasErrors('limit');
    $this->actingAs($this->ann)->put($url, ['limit' => 5])->assertRedirect();
    expect($this->review->wipLimit->limit)->toBe(5);
    $this->actingAs($this->ann)->put($url, ['limit' => null])->assertRedirect();
    expect($this->review->fresh()->wipLimit)->toBeNull();
});

test('an archived project refuses a WIP limit', function () {
    app(ProjectService::class)->archive($this->web, $this->ann);

    expect(fn () => app(BoardService::class)->setWipLimit($this->review, $this->ann, 4))->toThrow(AuthorizationException::class, 'WEB is archived.');
});

test('board drag on the web is a 422 keyed wip_limit (nothing saved), then moves with confirm: true', function () {
    $this->actingAs($this->ann)->post(w('/issues/WEB-3/move'), ['status' => 'In Review'])
        ->assertSessionHasErrors(['wip_limit' => 'In Review is at its limit (2 of 2). Move WEB-3 anyway?'])->assertSessionDoesntHaveErrors('confirm');
    // As JSON (Inertia's XHR sees the same bag): a 422 with the wip_limit key.
    $this->actingAs($this->ann)->postJson(w('/issues/WEB-3/move'), ['status' => 'In Review'])->assertUnprocessable()->assertJsonValidationErrors(['wip_limit'])->assertJsonMissingValidationErrors(['confirm']);
    expect(($this->status)('WEB-3'))->toBe('To Do');

    $this->actingAs($this->ann)->post(w('/issues/WEB-3/move'), ['status' => 'In Review', 'confirm' => true])->assertSessionHasNoErrors();
    expect(($this->status)('WEB-3'))->toBe('In Review');

    // Already over: the next one says so.
    $this->actingAs($this->ann)->post(w('/issues/WEB-4/move'), ['status' => 'In Review'])
        ->assertSessionHasErrors(['wip_limit' => 'In Review is over its limit (3 of 2). Move WEB-4 anyway?']);
});

test('the issue page status change asks the same way; a move inside the column or out of it never asks', function () {
    $this->actingAs($this->ann)->patch(w('/issues/WEB-3'), ['status' => 'In Review', 'version' => 1])->assertSessionHasErrors('wip_limit');
    $this->actingAs($this->ann)->patch(w('/issues/WEB-1'), ['status' => 'Done', 'version' => 1])->assertSessionHasNoErrors();
    $this->actingAs($this->ann)->patch(w('/issues/WEB-3'), ['status' => 'In Review', 'version' => 1])->assertSessionHasNoErrors();
    expect(($this->status)('WEB-3'))->toBe('In Review');
});

test('a blocked issue going over the limit is asked once, with both keys; one confirm: true answers both', function () {
    app(LinkService::class)->link(app(IssueService::class)->resolve($this->ann, 'WEB-4'), 'blocks', app(IssueService::class)->resolve($this->ann, 'WEB-3'), $this->ann);
    // In Review is an In Progress-category status, so the 2-D4 gate asks too.
    $this->actingAs($this->ann)->post(w('/issues/WEB-3/move'), ['status' => 'In Review'])
        ->assertSessionHasErrors(['confirm' => 'WEB-3 is blocked by WEB-4 (To Do), which isn\'t resolved.', 'wip_limit' => 'In Review is at its limit (2 of 2). Move WEB-3 anyway?']);
    $this->actingAs($this->ann)->post(w('/issues/WEB-3/move'), ['status' => 'In Review', 'confirm' => true])->assertSessionHasNoErrors();
    expect(($this->status)('WEB-3'))->toBe('In Review');
});

test('REST move and update save and warn with wip_limit', function () {
    apiAs($this->ann);
    $this->postJson('/api/v1/issues/WEB-3/move', ['status' => 'In Review'])->assertOk()
        ->assertJsonPath('data.status', 'In Review')
        ->assertJsonPath('data.warnings', [['code' => 'wip_limit', 'message' => 'In Review is over its WIP limit (3 of 2) with WEB-3.']]);
    $this->patchJson('/api/v1/issues/WEB-4', ['status' => 'In Review', 'version' => 1])->assertOk()
        ->assertJsonPath('data.warnings.0.message', 'In Review is over its WIP limit (4 of 2) with WEB-4.');
    // Under the limit: no warnings key.
    $this->postJson('/api/v1/issues/WEB-1/move', ['status' => 'Done'])->assertStatus(202);
});

test('REST bulk saves every item and warns on each that goes over', function () {
    apiAs($this->ann);
    $this->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-3', 'version' => 1, 'status' => 'In Review'], ['key' => 'WEB-4', 'version' => 1, 'priority' => 'high']]])
        ->assertOk()
        ->assertJsonPath('data.0.warnings.0.code', 'wip_limit')
        ->assertJsonMissingPath('data.1.warnings');
    expect(($this->status)('WEB-3'))->toBe('In Review');
});

test('MCP move_issue and update_issue save and warn', function () {
    apiAs($this->ann);
    PmServer::tool(MoveIssue::class, ['issue' => 'WEB-3', 'status' => 'In Review'])->assertOk()
        ->assertSee(['Moved WEB-3 to In Review. In Review is over its WIP limit (3 of 2) with WEB-3.', '"code":"wip_limit"']);
    PmServer::tool(UpdateIssue::class, ['issue' => 'WEB-4', 'version' => 1, 'status' => 'In Review'])->assertOk()
        ->assertSee('Updated WEB-4. In Review is over its WIP limit (4 of 2) with WEB-4.');
    expect(($this->status)('WEB-4'))->toBe('In Review');
});

test('MCP bulk_update_issues names each warned card', function () {
    apiAs($this->ann);
    PmServer::tool(BulkUpdateIssues::class, ['updates' => [['key' => 'WEB-3', 'version' => 1, 'status' => 'In Review'], ['key' => 'WEB-4', 'version' => 1, 'status' => 'In Review']]])->assertOk()
        ->assertSee(['In Review is over its WIP limit (3 of 2) with WEB-3.', 'In Review is over its WIP limit (4 of 2) with WEB-4.', '"warnings":[{"code":"wip_limit"']);
});

test('web bulk: preview lists each issue that would go over; apply without confirm asks; with confirm applies all', function () {
    $bulk = app(BulkEditService::class);
    $this->actingAs($this->ann);
    useWorkspace($this->web->workspace);

    $preview = $bulk->preview($this->ann, ['keys' => ['WEB-3', 'WEB-4']], ['status' => 'In Review']);
    // In the list's order (newest first).
    expect($preview['warned'])->toEqual([
        ['key' => 'WEB-4', 'code' => 'wip_limit', 'message' => 'In Review is at its limit (2 of 2). Move WEB-4 anyway?'],
        ['key' => 'WEB-3', 'code' => 'wip_limit', 'message' => 'In Review is over its limit (3 of 2). Move WEB-3 anyway?'],
    ]);
    try {
        $bulk->apply($this->ann, $preview['items'], ['status' => 'In Review'], false);
        $this->fail('Expected the WIP question.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['wip_limit' => ['In Review is at its limit (2 of 2). Move WEB-4 anyway? In Review is over its limit (3 of 2). Move WEB-3 anyway?']]);
    }
    expect(($this->status)('WEB-3'))->toBe('To Do');

    $result = $bulk->apply($this->ann, $preview['items'], ['status' => 'In Review'], true);
    expect($result['applied'])->toBe(['WEB-4', 'WEB-3']);
});

test('web bulk: an Epic never counts toward or is named by the WIP question, in either key order', function () {
    $bulk = app(BulkEditService::class);
    $this->actingAs($this->ann);
    useWorkspace($this->web->workspace);

    // First the epic is the older key, then the newer one (the list is newest first).
    foreach ([['epic', 'story'], ['story', 'epic']] as [$first, $second]) {
        $one = makeIssue($this->web, $this->ann, ['title' => 'One', 'type' => $first]);
        $two = makeIssue($this->web, $this->ann, ['title' => 'Two', 'type' => $second]);
        $story = $first === 'story' ? $one : $two;
        $preview = $bulk->preview($this->ann, ['keys' => [$one->key, $two->key]], ['status' => 'In Review']);

        expect(array_column($preview['warned'], 'key'))->toBe([$story->key]);
        try {
            $bulk->apply($this->ann, $preview['items'], ['status' => 'In Review'], false);
            $this->fail('Expected the WIP question.');
        } catch (ValidationException $e) {
            expect($e->errors()['wip_limit'][0])->toBe("In Review is at its limit (2 of 2). Move {$story->key} anyway?");
        }
        expect($bulk->apply($this->ann, $preview['items'], ['status' => 'In Review'], true)['applied'])->toHaveCount(2);
        // Back out, so the column is at its limit again for the second round.
        foreach ([$one, $two] as $i) {
            app(IssueService::class)->update($i->fresh(), $this->ann, ['status' => 'To Do', 'confirm' => true]);
        }
    }
});

test('web bulk preview with room for one names only the one that goes over', function () {
    app(BoardService::class)->setWipLimit($this->review, $this->ann, 3);
    $preview = app(BulkEditService::class)->preview($this->ann, ['keys' => ['WEB-3', 'WEB-4']], ['status' => 'In Review']);

    expect($preview['warned'])->toEqual([['key' => 'WEB-3', 'code' => 'wip_limit', 'message' => 'In Review is at its limit (3 of 3). Move WEB-3 anyway?']]);
});

test('Undo neither asks nor warns', function () {
    $issues = app(IssueService::class);
    $issue = $issues->resolve($this->ann, 'WEB-1');
    $issues->update($issue, $this->ann, ['status' => 'To Do']);
    $issues->update($issues->resolve($this->ann, 'WEB-3'), $this->ann, ['status' => 'In Review']);
    // WEB-1 back into the full column, as the toast's Undo sends it.
    $this->actingAs($this->ann)->post(w('/issues/WEB-1/move'), ['status' => 'In Review', 'undo_of' => $issue->fresh()->version])->assertSessionHasNoErrors();

    $undone = $issues->update($issues->resolve($this->ann, 'WEB-4'), $this->ann, ['status' => 'In Review', 'version' => 1], 'undid');
    expect(($this->status)('WEB-1'))->toBe('In Review')->and($undone->warnings)->toBe([]);
});

test('an approval moves into a full Done column without asking or warning', function () {
    app(BoardService::class)->setWipLimit($this->web->columns()->where('name', 'Done')->sole(), $this->ann, 1);
    makeIssue($this->web, $this->ann, ['status' => 'Done']);
    apiAs($this->ann);
    $this->postJson('/api/v1/issues/WEB-3/move', ['status' => 'Done'])->assertStatus(202);

    $approved = app(ApprovalService::class)->approve(ApprovalRequest::sole(), (clone $this->ann)->withAccessToken(null));
    expect($approved->status->value)->toBe('approved')->and(($this->status)('WEB-3'))->toBe('Done');
});

test('cleared Done issues, epics and deleted issues do not count', function () {
    $done = $this->web->columns()->where('name', 'Done')->sole();
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false, 'done_clear_days' => 14]);
    app(BoardService::class)->setWipLimit($done, $this->ann, 1);
    $this->travel(-20)->days();
    makeIssue($this->web, $this->ann, ['status' => 'Done']);
    $this->travelBack();
    makeIssue($this->web, $this->ann, ['status' => 'Done', 'type' => 'epic']);
    app(IssueService::class)->delete(makeIssue($this->web, $this->ann, ['status' => 'Done']), $this->ann);

    $this->actingAs($this->ann)->post(w('/issues/WEB-3/move'), ['status' => 'Done'])->assertSessionHasNoErrors();
    expect(($this->status)('WEB-3'))->toBe('Done');
});

test('the board shows each column\'s limit and how many count toward it', function () {
    $this->actingAs($this->ann)->get(w('/projects/WEB'))->assertInertia(fn (Assert $page) => $page
        ->where('board.columns.2.name', 'In Review')
        ->where('board.columns.2.wip_limit', 2)
        ->where('board.columns.2.wip_count', 2)
        ->where('board.columns.0.wip_limit', null)
        ->where('can.manage', true));
    apiAs($this->ann);
    $this->getJson('/api/v1/projects/WEB/columns')->assertOk()->assertJsonPath('data.2.wip_limit', 2)->assertJsonPath('data.0.wip_limit', null);
});

test('M2: a column deleted before the limit is saved is a 404 naming the columns, and nothing is written', function () {
    $blocked = app(ColumnService::class)->create($this->web, $this->ann, ['name' => 'Blocked']);
    // Deleted after the request bound it, before setWipLimit takes the project lock.
    Column::whereKey($blocked->id)->delete();

    try {
        app(BoardService::class)->setWipLimit($blocked, $this->ann, 3);
        $this->fail('Expected a 404.');
    } catch (ValidationException $e) {
        expect($e->status)->toBe(404)->and($e->errors()['column'][0])->toBe('Column "Blocked" was not found in WEB. Columns: To Do, In Progress, In Review, Done.');
    }
    expect(ColumnWipLimit::where('column_id', $blocked->id)->exists())->toBeFalse();
});

test('M4: the Done-clearing cutoff is read once per board load and once per move\'s WIP check', function () {
    $cutoffs = 0;
    DB::listen(function ($q) use (&$cutoffs) {
        $cutoffs += (int) str_contains($q->sql, 'max(`completed_at`)');
    });

    app(BoardService::class)->board($this->web->refresh(), [], $this->ann, 'epic');
    expect($cutoffs)->toBe(1);

    $cutoffs = 0;
    apiAs($this->ann);
    $this->postJson('/api/v1/issues/WEB-3/move', ['status' => 'In Review'])->assertOk()->assertJsonPath('data.warnings.0.code', 'wip_limit');
    expect($cutoffs)->toBe(1);
});

test('ponytail: with no limits, a bulk move looks for limits once per project and a single move once', function () {
    $ops = makeProject($this->ann, 'OPS');
    foreach (range(1, 20) as $n) {
        makeIssue($ops, $this->ann, $n % 2 ? [] : ['status' => 'In Progress']);
    }
    $lookups = 0;
    DB::listen(function ($q) use (&$lookups) {
        $lookups += (int) str_contains($q->sql, 'column_wip_limits');
    });

    $preview = app(BulkEditService::class)->preview($this->ann, ['keys' => array_map(fn ($n) => "OPS-{$n}", range(1, 20))], ['status' => 'In Review']);
    expect($preview['warned'])->toBe([])->and($lookups)->toBe(1);

    $lookups = 0;
    app(IssueService::class)->update(app(IssueService::class)->resolve($this->ann, 'OPS-1'), $this->ann, ['status' => 'Done']);
    expect($lookups)->toBe(1);
});

test('column create and update answers carry wip_limit (REST and MCP)', function () {
    apiAsPerson($this->ann);
    $this->postJson('/api/v1/projects/WEB/columns', ['name' => 'Blocked'])->assertCreated()->assertJsonPath('data.wip_limit', null);
    $this->patchJson('/api/v1/projects/WEB/columns/In Review', ['name' => 'Review'])->assertOk()->assertJsonPath('data.wip_limit', 2);
    PmServer::tool(UpdateColumn::class, ['project' => 'WEB', 'column' => 'Review', 'name' => 'In Review'])->assertOk()->assertSee('"wip_limit":2');
    PmServer::tool(CreateColumn::class, ['project' => 'WEB', 'name' => 'QA'])->assertOk()->assertSee('"wip_limit":null');
});
