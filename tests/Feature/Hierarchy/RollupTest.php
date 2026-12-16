<?php

use App\Models\User;
use App\Services\IssueService;
use App\Services\IssueTreeService;

// 9-R11: rollups over the direct children the viewer can see.

beforeEach(function () {
    $this->ann = User::factory()->create();
    makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->epic = makeIssue($this->web, $this->ann, ['title' => 'Epic', 'type' => 'epic']);
});

test('an epic with done, open, Won\'t do and unestimated children', function () {
    makeIssue($this->web, $this->ann, ['parent' => 'WEB-1', 'status' => 'Done', 'story_points' => 3, 'due_date' => '2026-12-20']);
    makeIssue($this->web, $this->ann, ['parent' => 'WEB-1', 'status' => 'Done', 'resolution' => 'wont_do', 'story_points' => 5, 'due_date' => '2026-12-01']);
    $story = makeIssue($this->web, $this->ann, ['parent' => 'WEB-1', 'type' => 'story', 'story_points' => 8, 'due_date' => '2027-01-15']);
    makeIssue($this->web, $this->ann, ['parent' => 'WEB-1']);
    // A sub-task's points never add to the epic's (no double count); a deleted child never counts.
    makeIssue($this->web, $this->ann, ['parent' => $story->key, 'story_points' => 13, 'status' => 'Done']);
    app(IssueService::class)->delete(makeIssue($this->web, $this->ann, ['parent' => 'WEB-1', 'story_points' => 21]), $this->ann);

    expect(app(IssueTreeService::class)->rollup($this->epic->fresh(), $this->ann))->toBe([
        'children' => 4, 'done' => 1, 'percent' => 25,
        'points' => ['total' => 16.0, 'done' => 3.0],
        'estimate' => ['unit' => 'points', 'total' => 16.0, 'done' => 3.0],
        'due' => ['earliest' => '2026-12-01', 'latest' => '2027-01-15'],
    ]);
    expect(app(IssueTreeService::class)->rollup($story->fresh(), $this->ann))->toMatchArray(['children' => 1, 'done' => 1, 'percent' => 100, 'points' => ['total' => 13.0, 'done' => 13.0]]);
});

test('no children: zeros and no dates; REST get shows the rollup, the children and the ancestors', function () {
    expect(app(IssueTreeService::class)->rollup($this->epic, $this->ann))->toBe([
        'children' => 0, 'done' => 0, 'percent' => 0, 'points' => ['total' => 0.0, 'done' => 0.0], 'estimate' => ['unit' => 'points', 'total' => 0.0, 'done' => 0.0], 'due' => ['earliest' => null, 'latest' => null],
    ]);

    $initiative = makeIssue($this->web, $this->ann, ['title' => 'Grow', 'type' => 'initiative']);
    apiAs($this->ann);
    $this->patchJson('/api/v1/issues/WEB-1', ['parent' => $initiative->key, 'version' => 1])->assertOk();
    makeIssue($this->web, $this->ann, ['title' => 'Child', 'parent' => 'WEB-1', 'story_points' => 2]);

    $this->getJson('/api/v1/issues/WEB-1')->assertOk()
        ->assertJsonPath('data.rollup.children', 1)->assertJsonPath('data.rollup.points.total', 2)
        ->assertJsonPath('data.children.0.key', 'WEB-3')->assertJsonPath('data.children.0.type', 'Task')->assertJsonPath('data.children.0.status', 'To Do')
        ->assertJsonPath('data.ancestors', [['key' => 'WEB-2', 'title' => 'Grow', 'type' => 'Initiative', 'level' => 2]]);
    // Lists stay lean.
    $this->getJson('/api/v1/projects/WEB/issues')->assertOk()->assertJsonMissingPath('data.0.rollup')->assertJsonMissingPath('data.0.ancestors');
});
