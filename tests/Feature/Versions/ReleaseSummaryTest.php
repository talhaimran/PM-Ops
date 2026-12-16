<?php

use App\Models\DevLink;
use App\Models\User;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\VersionService;

// 8-R10: the release page's counts and warnings, through FilterService with the viewer.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->svc = app(VersionService::class);
    $this->v10 = $this->svc->create($this->project, $this->ann, ['name' => '1.0']);
    $this->svc->create($this->project, $this->ann, ['name' => '1.1']);
});

test('counts per category, open vs resolved and points; deleted, affects-only and other versions are left out', function () {
    makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0'], 'story_points' => 3]);
    makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0'], 'status' => 'In Progress', 'story_points' => 5]);
    makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0'], 'status' => 'Done', 'story_points' => 2]);
    makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0'], 'status' => 'Done', 'resolution' => 'wont_do', 'story_points' => 1]);
    makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0']]);
    app(IssueService::class)->delete(makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0'], 'story_points' => 8]), $this->ann);
    makeIssue($this->project, $this->ann, ['affects_versions' => ['1.0'], 'story_points' => 13]);
    makeIssue($this->project, $this->ann, ['fix_versions' => ['1.1'], 'story_points' => 21]);

    expect($this->svc->summary($this->v10, $this->ann))->toBe([
        'categories' => ['todo' => 2, 'in_progress' => 1, 'done' => 2],
        'open' => 3,
        'resolved' => 2,
        // Done points count resolution Done only, as sprint points do.
        'points' => ['total' => 11.0, 'done' => 2.0],
        'estimate' => ['unit' => 'points', 'total' => 11.0, 'done' => 2.0],
        'warnings' => [['code' => 'open_issues', 'message' => '3 issues are still open.', 'count' => 3]],
    ]);
});

test('an empty version has zero counts and no warnings', function () {
    expect($this->svc->summary($this->v10, $this->ann))->toBe([
        'categories' => ['todo' => 0, 'in_progress' => 0, 'done' => 0], 'open' => 0, 'resolved' => 0,
        'points' => ['total' => 0.0, 'done' => 0.0], 'estimate' => ['unit' => 'points', 'total' => 0.0, 'done' => 0.0], 'warnings' => [],
    ]);
});

test('warnings: open issues, open issues that are blocked, and issues with an open pull request; counts only, in the singular too', function () {
    $blocked = makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0']]);
    $blocker = makeIssue($this->project, $this->ann, ['title' => 'Blocker']);
    app(LinkService::class)->link($blocker, 'blocks', $blocked, $this->ann);
    // A blocker that is resolved no longer blocks.
    $free = makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0']]);
    app(LinkService::class)->link(makeIssue($this->project, $this->ann, ['status' => 'Done']), 'blocks', $free, $this->ann);
    $done = makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0'], 'status' => 'Done']);
    DevLink::create(['issue_id' => $done->id, 'type' => 'pr', 'external_id' => 'acme/web:pr-1', 'title' => 'PR', 'state' => 'open', 'url' => 'https://github.com/acme/web/pull/1']);
    DevLink::create(['issue_id' => $free->id, 'type' => 'pr', 'external_id' => 'acme/web:pr-2', 'title' => 'PR', 'state' => 'merged', 'url' => 'https://github.com/acme/web/pull/2']);

    $warnings = $this->svc->summary($this->v10, $this->ann)['warnings'];

    expect($warnings)->toBe([
        ['code' => 'open_issues', 'message' => '2 issues are still open.', 'count' => 2],
        ['code' => 'blocked', 'message' => '1 open issue is blocked.', 'count' => 1],
        ['code' => 'open_prs', 'message' => '1 issue has an open pull request.', 'count' => 1],
    ]);

    app(LinkService::class)->link(makeIssue($this->project, $this->ann), 'blocks', $free, $this->ann);
    DevLink::create(['issue_id' => $blocked->id, 'type' => 'pr', 'external_id' => 'acme/web:pr-3', 'title' => 'PR', 'state' => 'draft', 'url' => 'https://github.com/acme/web/pull/3']);
    app(IssueService::class)->update($blocked, $this->ann, ['status' => 'Done']);
    app(IssueService::class)->delete($done, $this->ann);

    expect($this->svc->summary($this->v10, $this->ann)['warnings'])->toBe([
        ['code' => 'open_issues', 'message' => '1 issue is still open.', 'count' => 1],
        ['code' => 'blocked', 'message' => '1 open issue is blocked.', 'count' => 1],
        ['code' => 'open_prs', 'message' => '1 issue has an open pull request.', 'count' => 1],
    ]);
});

test('REST show carries the summary for the viewer', function () {
    makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0'], 'story_points' => 3]);
    apiAs($this->ann);

    $this->getJson('/api/v1/projects/WEB/versions/1.0')->assertOk()
        ->assertJsonPath('meta.summary.open', 1)
        ->assertJsonPath('meta.summary.categories', ['todo' => 1, 'in_progress' => 0, 'done' => 0])
        ->assertJsonPath('meta.summary.warnings.0.code', 'open_issues');
});
