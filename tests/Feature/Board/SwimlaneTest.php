<?php

use App\Enums\ProjectRole;
use App\Http\Resources\BoardResource;
use App\Models\Issue;
use App\Models\User;
use App\Services\BoardService;
use App\Services\IssueService;
use App\Services\ProjectService;

// 10-R11: lanes and totals come from BoardService::board; an epic lane never names an epic the viewer can't see.

beforeEach(function () {
    $this->ann = User::factory()->create(['name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->zoe = addMember($this->web, User::factory()->create(['name' => 'Zoe']), ProjectRole::Member);
    $this->bob = addMember($this->web, User::factory()->create(['name' => 'Bob']), ProjectRole::Member);
    $this->board = fn (string $lanes, ?User $as = null) => app(BoardService::class)->board($this->web->refresh(), [], $as ?? $this->ann, $lanes);
    $this->laneOf = fn (array $board) => $board['columns']->flatMap->issues->mapWithKeys(fn (Issue $i) => [$i->key => $i->lane])->all();
});

test('assignee lanes by name, Unassigned last', function () {
    makeIssue($this->web, $this->ann, ['assignee' => $this->zoe->email]);
    makeIssue($this->web, $this->ann);
    makeIssue($this->web, $this->ann, ['assignee' => $this->bob->email]);

    $board = ($this->board)('assignee');
    expect($board['lanes'])->toBe([
        ['key' => "assignee:{$this->bob->id}", 'name' => 'Bob'],
        ['key' => "assignee:{$this->zoe->id}", 'name' => 'Zoe'],
        ['key' => 'assignee:none', 'name' => 'Unassigned'],
    ])->and(($this->laneOf)($board))->toBe(['WEB-1' => "assignee:{$this->zoe->id}", 'WEB-2' => 'assignee:none', 'WEB-3' => "assignee:{$this->bob->id}"]);
});

test('priority lanes from highest to lowest, only those in use', function () {
    makeIssue($this->web, $this->ann, ['priority' => 'low']);
    makeIssue($this->web, $this->ann, ['priority' => 'highest']);

    expect(($this->board)('priority')['lanes'])->toBe([['key' => 'priority:highest', 'name' => 'Highest'], ['key' => 'priority:low', 'name' => 'Low']]);
});

test('epic lanes by the epic\'s rank; a sub-task goes in its parent\'s epic; No epic last', function () {
    $second = makeIssue($this->web, $this->ann, ['type' => 'epic', 'title' => 'Second']);
    $first = makeIssue($this->web, $this->ann, ['type' => 'epic', 'title' => 'First']);
    Issue::whereKey($first->id)->update(['rank' => 1]);
    $story = makeIssue($this->web, $this->ann, ['parent' => $first->key]);
    makeIssue($this->web, $this->ann, ['type' => 'subtask', 'parent' => $story->key]);
    makeIssue($this->web, $this->ann, ['parent' => $second->key]);
    makeIssue($this->web, $this->ann);

    $board = ($this->board)('epic');
    expect($board['lanes'])->toBe([
        ['key' => "epic:{$first->id}", 'name' => 'WEB-2 First'],
        ['key' => "epic:{$second->id}", 'name' => 'WEB-1 Second'],
        ['key' => 'epic:none', 'name' => 'No epic'],
    ])->and(($this->laneOf)($board))->toBe(['WEB-3' => "epic:{$first->id}", 'WEB-4' => "epic:{$first->id}", 'WEB-5' => "epic:{$second->id}", 'WEB-6' => 'epic:none']);
});

test('an epic the viewer cannot see (another project, or deleted) is never named: the card goes to No epic', function () {
    $ops = makeProject($this->ann, 'OPS');
    $hidden = makeIssue($ops, $this->ann, ['type' => 'epic', 'title' => 'Secret plan']);
    $gone = makeIssue($this->web, $this->ann, ['type' => 'epic', 'title' => 'Gone']);
    $card = makeIssue($this->web, $this->ann);
    $other = makeIssue($this->web, $this->ann, ['parent' => $gone->key]);
    // Only data from before the level rule could point here; the board still mustn't leak it.
    Issue::whereKey($card->id)->update(['parent_id' => $hidden->id]);
    app(IssueService::class)->delete($gone, $this->ann);
    asWorkspaceMember($this->zoe);

    $board = ($this->board)('epic', $this->zoe);
    expect($board['lanes'])->toBe([['key' => 'epic:none', 'name' => 'No epic']])
        ->and(json_encode((new BoardResource($board))->resolve()))->not->toContain('Secret plan')->not->toContain('OPS-');
    expect($other->fresh()->trashed())->toBeFalse();
});

test('no swimlanes: no lanes and no lane key on cards', function () {
    makeIssue($this->web, $this->ann);

    $board = ($this->board)('none');
    expect($board['lanes'])->toBeNull()
        ->and((new BoardResource($board))->resolve()['columns'][0]['issues'][0])->not->toHaveKey('lane');
});

test('column totals: the sum in the project\'s unit and the count, over the cards shown after clearing and filters', function () {
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false, 'done_clear_days' => 1]);
    makeIssue($this->web, $this->ann, ['story_points' => 3, 'estimate_hours' => 2.5]);
    makeIssue($this->web, $this->ann, ['story_points' => 5, 'type' => 'bug']);
    makeIssue($this->web, $this->ann, ['type' => 'epic', 'story_points' => 40]);
    $this->travel(-5)->days();
    makeIssue($this->web, $this->ann, ['story_points' => 8, 'status' => 'Done']);
    $this->travelBack();

    $resolve = fn (array $filters = []) => (new BoardResource(app(BoardService::class)->board($this->web->refresh(), $filters, $this->ann)))->resolve()['columns'];
    expect($resolve()[0])->toMatchArray(['estimate_total' => 8, 'issue_count' => 2])
        ->and($resolve()[3])->toMatchArray(['estimate_total' => 0, 'issue_count' => 0, 'cleared' => 1])
        ->and($resolve(['type' => 'bug'])[0])->toMatchArray(['estimate_total' => 5, 'issue_count' => 1]);

    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['estimate_unit' => 'hours']);
    expect($resolve()[0])->toMatchArray(['estimate_total' => 2.5, 'issue_count' => 2]);
});
