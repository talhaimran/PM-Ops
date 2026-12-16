<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\TimelineService;

// Review Focus 2, 10-R12: a hidden issue never shows on the timeline: no row, no arrow, no span, no progress, no
// has_children, no parent key, whether asked for by expand or reached through a link.

beforeEach(function () {
    $this->ann = User::factory()->create();
    makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->bob = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    $this->issues = app(IssueService::class);
    $this->timeline = fn (User $viewer, array $params = []) => app(TimelineService::class)->timeline($this->web, $viewer, $params);
});

test('an Initiative whose only child is hidden has no span, no progress and no children for that viewer', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Init', 'type' => 'initiative']); // WEB-1
    makeIssue($this->ops, $this->ann, ['title' => 'Hidden epic', 'type' => 'epic', 'parent' => 'WEB-1', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31', 'story_points' => 5]);

    $bob = ($this->timeline)($this->bob, ['expand' => ['WEB-1']]);
    expect($bob['rows'])->toBe([])
        ->and($bob['unscheduled'][0])->toMatchArray(['key' => 'WEB-1', 'start' => null, 'due' => null, 'derived' => false, 'progress' => null, 'has_children' => false])
        ->and(json_encode($bob))->not->toContain('OPS')->not->toContain('Hidden');

    // ann sees the span the child gives.
    expect(($this->timeline)($this->ann)['rows'][0])->toMatchArray(['key' => 'WEB-1', 'start' => '2026-12-01', 'due' => '2026-12-31', 'derived' => true, 'has_children' => true]);
});

test('expanding a hidden key, or a key from another project, adds nothing', function () {
    makeIssue($this->ops, $this->ann, ['title' => 'Ops epic', 'type' => 'epic', 'due_date' => '2026-12-31']);
    makeIssue($this->ops, $this->ann, ['title' => 'Ops story', 'type' => 'story', 'parent' => 'OPS-1', 'due_date' => '2026-12-30']);
    makeIssue($this->web, $this->ann, ['title' => 'Web epic', 'type' => 'epic', 'due_date' => '2026-12-31']);

    expect(collect(($this->timeline)($this->bob, ['expand' => ['OPS-1', 'WEB-9']])['rows'])->pluck('key')->all())->toBe(['WEB-1'])
        // Even for someone who sees OPS, an OPS epic is not in WEB's timeline, so expanding it adds nothing.
        ->and(collect(($this->timeline)($this->ann, ['expand' => ['OPS-1']])['rows'])->pluck('key')->all())->toBe(['WEB-1']);
});

test('an epic under a hidden Initiative is a root with no parent named', function () {
    makeIssue($this->ops, $this->ann, ['title' => 'Ops init', 'type' => 'initiative']); // OPS-1
    makeIssue($this->web, $this->ann, ['title' => 'Web epic', 'type' => 'epic', 'parent' => 'OPS-1', 'due_date' => '2026-12-31']);

    $bob = ($this->timeline)($this->bob);
    expect($bob['rows'][0])->toMatchArray(['key' => 'WEB-1', 'parent' => null])->and(json_encode($bob))->not->toContain('OPS');
});

test('deleted issues leave no row, span or arrow; an epic under a deleted Initiative becomes a root', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Init', 'type' => 'initiative']); // WEB-1
    makeIssue($this->web, $this->ann, ['title' => 'Epic', 'type' => 'epic', 'parent' => 'WEB-1', 'start_date' => '2026-12-01', 'due_date' => '2026-12-05']); // WEB-2
    makeIssue($this->web, $this->ann, ['title' => 'Other', 'type' => 'epic', 'start_date' => '2026-12-06', 'due_date' => '2026-12-09']); // WEB-3
    app(LinkService::class)->link($this->issues->resolve($this->ann, 'WEB-2'), 'precedes', $this->issues->resolve($this->ann, 'WEB-3'), $this->ann);
    $this->issues->delete($this->issues->resolve($this->ann, 'WEB-3'), $this->ann);

    $t = ($this->timeline)($this->bob, ['expand' => ['WEB-1']]);
    expect(collect($t['rows'])->pluck('key')->all())->toBe(['WEB-1', 'WEB-2'])->and($t['arrows'])->toBe([]);

    $this->issues->delete($this->issues->resolve($this->ann, 'WEB-1'), $this->ann);
    expect(collect(($this->timeline)($this->bob)['rows'])->map(fn ($r) => [$r['key'], $r['parent']])->all())->toBe([['WEB-2', null]]);
});

test('an agent limited to WEB sees no OPS row or arrow, over REST and MCP', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Init', 'type' => 'initiative', 'due_date' => '2026-12-31']); // WEB-1
    makeIssue($this->web, $this->ann, ['title' => 'Web epic', 'type' => 'epic', 'parent' => 'WEB-1', 'due_date' => '2026-12-20']); // WEB-2
    makeIssue($this->ops, $this->ann, ['title' => 'Secret epic', 'type' => 'epic', 'parent' => 'WEB-1', 'due_date' => '2026-12-21']); // OPS-1
    app(LinkService::class)->link($this->issues->resolve($this->ann, 'WEB-2'), 'precedes', $this->issues->resolve($this->ann, 'OPS-1'), $this->ann);
    [, $token] = makeAgent($this->ann, AgentLevel::Read, ['WEB']);

    $rest = asToken($token)->getJson('/api/v1/projects/WEB/timeline?expand[]=WEB-1')->assertOk();
    expect(collect($rest->json('data.rows'))->pluck('key')->all())->toBe(['WEB-1', 'WEB-2'])
        ->and($rest->json('data.arrows'))->toBe([])
        ->and($rest->getContent())->not->toContain('OPS')->not->toContain('Secret');

    $mcp = mcpJson($token, 'get_timeline', ['project' => 'WEB', 'expand' => ['WEB-1']]);
    expect(json_encode($mcp))->not->toContain('OPS')->not->toContain('Secret');
});

test('someone outside the project gets nothing from the page, REST or MCP', function () {
    $eve = addMember($this->ops, User::factory()->create(), ProjectRole::Member);
    makeIssue($this->web, $this->ann, ['title' => 'Web epic', 'type' => 'epic', 'due_date' => '2026-12-20']);

    $this->actingAs($eve)->get(w('/projects/WEB/timeline'))->assertForbidden();
    [, $token] = makeAgent($eve, AgentLevel::Read);
    asToken($token)->getJson('/api/v1/projects/WEB/timeline')->assertNotFound()->assertJsonMissingPath('data');
});

test('truncated counts real roots only: Epics under an Initiative and deleted issues never trip it, an extra root does', function () {
    config(['pm.timeline_roots' => 2]);
    foreach ([1, 3] as $init) {
        makeIssue($this->web, $this->ann, ['title' => "Init {$init}", 'type' => 'initiative', 'due_date' => '2026-12-31']);
        makeIssue($this->web, $this->ann, ['title' => "Epic of {$init}", 'type' => 'epic', 'parent' => "WEB-{$init}", 'due_date' => '2026-12-20']);
    }
    $gone = makeIssue($this->web, $this->ann, ['title' => 'Gone', 'type' => 'epic', 'due_date' => '2026-12-20']);
    $this->issues->delete($gone, $this->ann);

    $t = ($this->timeline)($this->bob, ['expand' => ['WEB-1', 'WEB-3']]);
    expect(collect($t['rows'])->pluck('key')->all())->toBe(['WEB-1', 'WEB-2', 'WEB-3', 'WEB-4'])->and($t['truncated'])->toBeFalse();

    makeIssue($this->web, $this->ann, ['title' => 'Standalone', 'type' => 'epic', 'due_date' => '2026-12-20']);
    $t = ($this->timeline)($this->bob);
    expect(collect($t['rows'])->pluck('key')->all())->toBe(['WEB-1', 'WEB-3'])->and($t['truncated'])->toBeTrue();
});

test('truncated at the child cap is true only when a visible child was left out', function () {
    config(['pm.timeline_children' => 2]);
    makeIssue($this->web, $this->ann, ['title' => 'Init', 'type' => 'initiative', 'due_date' => '2026-12-31']); // WEB-1
    makeIssue($this->web, $this->ann, ['title' => 'Epic A', 'type' => 'epic', 'parent' => 'WEB-1', 'due_date' => '2026-12-20']); // WEB-2
    makeIssue($this->web, $this->ann, ['title' => 'Epic B', 'type' => 'epic', 'parent' => 'WEB-1', 'due_date' => '2026-12-21']); // WEB-3
    // Hidden from bob: it never counts toward his cap.
    makeIssue($this->ops, $this->ann, ['title' => 'Ops epic', 'type' => 'epic', 'parent' => 'WEB-1', 'due_date' => '2026-12-22']);

    // The room is used up, but WEB-2 has no children: nothing was left out.
    $bob = ($this->timeline)($this->bob, ['expand' => ['WEB-1', 'WEB-2']]);
    expect(collect($bob['rows'])->pluck('key')->all())->toBe(['WEB-1', 'WEB-2', 'WEB-3'])->and($bob['truncated'])->toBeFalse();
    expect(($this->timeline)($this->ann, ['expand' => ['WEB-1']])['truncated'])->toBeTrue();

    makeIssue($this->web, $this->ann, ['title' => 'Story', 'type' => 'story', 'parent' => 'WEB-2', 'due_date' => '2026-12-10']);
    expect(($this->timeline)($this->bob, ['expand' => ['WEB-1', 'WEB-2']])['truncated'])->toBeTrue();
});
