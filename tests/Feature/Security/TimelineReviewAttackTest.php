<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\TimelineService;

// Task 5 review, Review Focus 2 and 10-R12: the root cap never makes an Epic a root while its Initiative is cut, and a
// deleted issue never trips `truncated`; an arrow never points at a row that isn't drawn; an agent whose owner can't see
// OPS gets no OPS span, progress or children.

beforeEach(function () {
    $this->ann = User::factory()->create();
    makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->bob = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    $this->issues = app(IssueService::class);
    $this->timeline = fn (User $viewer, array $params = []) => app(TimelineService::class)->timeline($this->web, $viewer, $params);
});

test('at the root cap a deleted Initiative is not counted, and a cut Initiative never leaves its Epic as a root', function () {
    $limit = TimelineService::ROOT_LIMIT;
    for ($n = 1; $n <= $limit; $n++) {
        makeIssue($this->web, $this->ann, ['title' => "Init {$n}", 'type' => 'initiative', 'due_date' => '2026-12-31']);
    }
    $deleted = makeIssue($this->web, $this->ann, ['title' => 'Gone', 'type' => 'initiative', 'due_date' => '2026-12-31']);
    $this->issues->delete($deleted, $this->ann);

    $t = ($this->timeline)($this->bob);
    expect($t['rows'])->toHaveCount($limit)->and($t['truncated'])->toBeFalse();

    // One more Initiative (cut by the cap) with an Epic under it: Initiatives sort first, so the Epic is never a root.
    makeIssue($this->web, $this->ann, ['title' => 'Last init', 'type' => 'initiative', 'due_date' => '2026-12-31']);
    makeIssue($this->web, $this->ann, ['title' => 'Orphan risk', 'type' => 'epic', 'parent' => 'WEB-'.($limit + 2), 'due_date' => '2026-12-20']);

    $t = ($this->timeline)($this->bob);
    expect($t['truncated'])->toBeTrue()
        ->and(collect([...$t['rows'], ...$t['unscheduled']])->pluck('type')->unique()->values()->all())->toBe(['Initiative'])
        ->and(json_encode($t))->not->toContain('Orphan risk');
});

test('a precedes link to a visible but undated row draws no arrow and does not break the timeline', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Dated', 'type' => 'epic', 'due_date' => '2026-12-20']); // WEB-1
    makeIssue($this->web, $this->ann, ['title' => 'Undated', 'type' => 'epic']); // WEB-2
    app(LinkService::class)->link($this->issues->resolve($this->ann, 'WEB-1'), 'precedes', $this->issues->resolve($this->ann, 'WEB-2'), $this->ann);

    $t = ($this->timeline)($this->bob);
    expect($t['arrows'])->toBe([])->and(collect($t['unscheduled'])->pluck('key')->all())->toBe(['WEB-2']);
});

test('an agent whose owner cannot see OPS gets no span, progress or has_children from an OPS child, over REST and MCP', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Init', 'type' => 'initiative']); // WEB-1
    makeIssue($this->ops, $this->ann, ['title' => 'Secret epic', 'type' => 'epic', 'parent' => 'WEB-1', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31', 'story_points' => 8, 'status' => 'Done']);
    // The agent itself names no projects: what it sees is its owner's.
    [, $token] = makeAgent($this->bob, AgentLevel::Read);

    $rest = asToken($token)->getJson('/api/v1/projects/WEB/timeline?expand[]=WEB-1')->assertOk();
    expect($rest->json('data.rows'))->toBe([])
        ->and($rest->json('data.unscheduled.0'))->toMatchArray(['key' => 'WEB-1', 'start' => null, 'due' => null, 'derived' => false, 'progress' => null, 'has_children' => false])
        ->and($rest->json('data.truncated'))->toBeFalse()
        ->and($rest->getContent())->not->toContain('OPS')->not->toContain('Secret');

    $mcp = mcpJson($token, 'get_timeline', ['project' => 'WEB', 'expand' => ['WEB-1']]);
    expect($mcp['unscheduled'][0]['has_children'])->toBeFalse()->and(json_encode($mcp))->not->toContain('OPS')->not->toContain('Secret');
});
