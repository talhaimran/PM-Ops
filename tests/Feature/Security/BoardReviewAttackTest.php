<?php

use App\Enums\AgentLevel;
use App\Models\BoardPreference;
use App\Models\Column;
use App\Models\ColumnWipLimit;
use App\Models\Issue;
use App\Models\User;
use App\Services\BoardService;
use App\Services\BulkEditService;
use App\Services\IssueService;
use App\Services\ProjectService;

// Task 4 review (step 10 PR 4): WIP counts, cleared counts and warnings never include issues the caller can't see,
// bulk preview keeps projects apart, held moves don't warn, and settings writes stop in a suspended workspace.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->column = fn ($project, string $name) => Column::where('project_id', $project->id)->where('name', $name)->sole();
    $this->status = fn (string $key) => app(IssueService::class)->resolve($this->ann, $key)->status->name;
});

test('OPS issues in the shared In Review and Done statuses never count on WEB\'s board, header or warning for a WEB-only agent', function () {
    foreach ([$this->web, $this->ops] as $project) {
        app(ProjectService::class)->updatePlanning($project, $this->ann, ['sprints_enabled' => false, 'done_clear_days' => 1]);
    }
    app(BoardService::class)->setWipLimit(($this->column)($this->web, 'In Review'), $this->ann, 2);
    makeIssue($this->web, $this->ann, ['status' => 'In Review']);
    makeIssue($this->web, $this->ann);
    makeIssue($this->web, $this->ann);
    foreach (range(1, 3) as $n) {
        makeIssue($this->ops, $this->ann, ['status' => 'In Review', 'title' => "Hidden {$n}"]);
    }
    $this->travel(-5)->days();
    makeIssue($this->ops, $this->ann, ['status' => 'Done', 'title' => 'Hidden old']);
    $this->travelBack();
    // The statuses are one workspace library: the same rows back both boards.
    expect(Issue::where('project_id', $this->ops->id)->value('status_id'))->toBe(Issue::where('project_id', $this->web->id)->where('number', 1)->value('status_id'));

    [, $token] = makeAgent($this->ann, AgentLevel::Write, ['WEB']);
    $columns = collect(asToken($token)->getJson('/api/v1/projects/WEB/board')->assertOk()->json('data.columns'))->keyBy('name');
    expect($columns['In Review'])->toMatchArray(['wip_limit' => 2, 'wip_count' => 1, 'issue_count' => 1])
        ->and($columns['Done']['cleared'])->toBe(0);

    asToken($token)->postJson('/api/v1/issues/WEB-2/move', ['status' => 'In Review'])->assertOk()->assertJsonMissingPath('data.warnings');
    asToken($token)->postJson('/api/v1/issues/WEB-3/move', ['status' => 'In Review'])->assertOk()
        ->assertJsonPath('data.warnings', [['code' => 'wip_limit', 'message' => 'In Review is over its WIP limit (3 of 2) with WEB-3.']]);
});

test('web bulk preview across two projects: each project\'s column is counted on its own', function () {
    app(BoardService::class)->setWipLimit(($this->column)($this->web, 'In Review'), $this->ann, 1);
    app(BoardService::class)->setWipLimit(($this->column)($this->ops, 'In Review'), $this->ann, 5);
    makeIssue($this->web, $this->ann, ['status' => 'In Review']);
    makeIssue($this->web, $this->ann);
    makeIssue($this->ops, $this->ann);
    $this->actingAs($this->ann);

    $preview = app(BulkEditService::class)->preview($this->ann, ['keys' => ['WEB-2', 'OPS-1']], ['status' => 'In Review']);

    expect($preview['warned'])->toEqual([['key' => 'WEB-2', 'message' => 'In Review is at its limit (1 of 1). Move WEB-2 anyway?']]);
});

test('an agent\'s held move into a full Done column neither warns nor counts; the issue stays put', function () {
    app(BoardService::class)->setWipLimit(($this->column)($this->web, 'Done'), $this->ann, 1);
    makeIssue($this->web, $this->ann, ['status' => 'Done']);
    makeIssue($this->web, $this->ann, ['status' => 'In Progress']);
    apiAs($this->ann);

    $this->postJson('/api/v1/issues/WEB-2/move', ['status' => 'Done'])->assertStatus(202)
        ->assertJsonPath('status', 'pending_approval')
        ->assertJsonMissingPath('issue.warnings');
    expect(($this->status)('WEB-2'))->toBe('In Progress');
});

test('a suspended workspace refuses WIP limits and board preferences', function () {
    $column = ($this->column)($this->web, 'In Review');
    $this->ws->forceFill(['suspended_at' => now()])->save();

    $this->actingAs($this->ann)->put(w("/projects/WEB/columns/{$column->id}/wip-limit"), ['limit' => 2]);
    $this->actingAs($this->ann)->put(w('/projects/WEB/board/preferences'), ['swimlanes' => 'epic']);

    expect(ColumnWipLimit::count())->toBe(0)->and(BoardPreference::count())->toBe(0);
});

// Minor M1 reproducer: 10-R10 exempts only Undo and approvals, but the web "overwrite" save (the conflict dialog's
// "Save mine over theirs", or any PATCH carrying overwrite: true) moves into a full column without asking.
test('a web overwrite into a full column asks like any other move', function () {
    app(BoardService::class)->setWipLimit(($this->column)($this->web, 'In Review'), $this->ann, 1);
    makeIssue($this->web, $this->ann, ['status' => 'In Review']);
    makeIssue($this->web, $this->ann);

    $this->actingAs($this->ann)->patch(w('/issues/WEB-2'), ['status' => 'In Review', 'version' => 1, 'overwrite' => true])
        ->assertSessionHasErrors('confirm');
    expect(($this->status)('WEB-2'))->toBe('To Do');
})->skip('M1: overwrite skips the WIP ask (as it skips 2-D4); unskip once the ruling is settled');
