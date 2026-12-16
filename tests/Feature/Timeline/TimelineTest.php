<?php

use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\GetTimeline;
use App\Models\User;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\TimelineService;
use App\Services\VersionService;
use Inertia\Testing\AssertableInertia as Assert;

// Spec 7.13, 10-R12: the project timeline. Roots are this project's visible Initiatives and Epics; expand adds visible
// children; a bar without dates spans its visible children; arrows join visible rows only.

beforeEach(function () {
    $this->travelTo('2026-12-16 09:00:00');
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    // bob sees WEB only.
    $this->bob = addMember($this->web, User::factory()->create(['email' => 'bob@example.com']), ProjectRole::Member);

    makeIssue($this->web, $this->ann, ['title' => 'Platform', 'type' => 'initiative', 'start_date' => '2026-12-01', 'due_date' => '2027-01-31']); // WEB-1
    makeIssue($this->web, $this->ann, ['title' => 'Auth', 'type' => 'epic', 'parent' => 'WEB-1', 'start_date' => '2026-12-01', 'due_date' => '2026-12-20']); // WEB-2
    makeIssue($this->web, $this->ann, ['title' => 'Billing', 'type' => 'epic']); // WEB-3: dates from its children
    makeIssue($this->web, $this->ann, ['title' => 'Invoices', 'type' => 'story', 'parent' => 'WEB-3', 'start_date' => '2026-12-05', 'due_date' => '2026-12-10', 'story_points' => 3, 'status' => 'Done']); // WEB-4
    makeIssue($this->web, $this->ann, ['title' => 'Refunds', 'type' => 'story', 'parent' => 'WEB-3', 'due_date' => '2026-12-18', 'story_points' => 1]); // WEB-5
    makeIssue($this->web, $this->ann, ['title' => 'Someday', 'type' => 'epic']); // WEB-6: no dates, no children
    makeIssue($this->web, $this->ann, ['title' => 'Loose story', 'type' => 'story', 'due_date' => '2026-12-12']); // WEB-7: not a root
    makeIssue($this->ops, $this->ann, ['title' => 'Ops rollout', 'type' => 'epic', 'parent' => 'WEB-1', 'start_date' => '2026-12-10', 'due_date' => '2027-01-10']); // OPS-1
    makeIssue($this->ops, $this->ann, ['title' => 'Ops only', 'type' => 'epic', 'start_date' => '2026-12-10', 'due_date' => '2026-12-11']); // OPS-2

    $links = app(LinkService::class);
    $issue = fn (string $key) => app(IssueService::class)->resolve($this->ann, $key);
    $links->link($issue('WEB-2'), 'precedes', $issue('WEB-3'), $this->ann);
    $links->link($issue('WEB-2'), 'precedes', $issue('OPS-1'), $this->ann);

    $versions = app(VersionService::class);
    $versions->create($this->web, $this->ann, ['name' => '1.0', 'release_date' => '2026-12-31']);
    $versions->create($this->web, $this->ann, ['name' => '2.0']);
    $versions->create($this->ops, $this->ann, ['name' => 'Ops 1', 'release_date' => '2026-12-20']);

    $this->timeline = fn (User $viewer, array $params = []) => app(TimelineService::class)->timeline($this->web, $viewer, $params);
});

test('roots are the project\'s Initiatives, then Epics not under one of them; undated bars go to unscheduled', function () {
    $t = ($this->timeline)($this->bob);

    expect(collect($t['rows'])->pluck('key')->all())->toBe(['WEB-1', 'WEB-3'])
        ->and(collect($t['unscheduled'])->pluck('key')->all())->toBe(['WEB-6'])
        ->and($t['rows'][0])->toMatchArray(['key' => 'WEB-1', 'title' => 'Platform', 'type' => 'Initiative', 'level' => 2, 'start' => '2026-12-01', 'due' => '2027-01-31', 'derived' => false, 'own_dates' => 'both', 'parent' => null, 'has_children' => true])
        ->and($t['today'])->toBe('2026-12-16')
        ->and($t['limits'])->toBe(['roots' => 200, 'children' => 500])
        ->and($t['releases'])->toBe([['name' => '1.0', 'date' => '2026-12-31', 'status' => 'unreleased']]);
});

test('a bar without dates spans its visible children and shows their progress in the unit', function () {
    $billing = collect(($this->timeline)($this->bob)['rows'])->firstWhere('key', 'WEB-3');

    expect($billing)->toMatchArray(['start' => '2026-12-05', 'due' => '2026-12-18', 'derived' => true, 'own_dates' => null, 'progress' => 75, 'has_children' => true]);
});

test('expand adds visible direct children, under their parent, from any project the viewer can see', function () {
    $ann = ($this->timeline)($this->ann, ['expand' => ['WEB-1', 'WEB-3']]);
    expect(collect($ann['rows'])->map(fn ($r) => [$r['key'], $r['parent']])->all())->toBe([
        ['WEB-1', null], ['WEB-2', 'WEB-1'], ['OPS-1', 'WEB-1'], ['WEB-3', null], ['WEB-4', 'WEB-3'], ['WEB-5', 'WEB-3'],
    ])->and($ann['arrows'])->toBe([['from' => 'WEB-2', 'to' => 'WEB-3'], ['from' => 'WEB-2', 'to' => 'OPS-1']]);

    // bob can't see OPS: no row, no arrow, no mention.
    $bob = ($this->timeline)($this->bob, ['expand' => ['WEB-1']]);
    expect(collect($bob['rows'])->pluck('key')->all())->toBe(['WEB-1', 'WEB-2', 'WEB-3'])
        ->and($bob['arrows'])->toBe([['from' => 'WEB-2', 'to' => 'WEB-3']])
        ->and(json_encode($bob))->not->toContain('OPS');
});

test('a child with no dates of its own sits in unscheduled with its parent named', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Undated', 'type' => 'story', 'parent' => 'WEB-3']); // WEB-8

    $t = ($this->timeline)($this->bob, ['expand' => ['WEB-3']]);

    expect(collect($t['unscheduled'])->map(fn ($r) => [$r['key'], $r['parent']])->all())->toBe([['WEB-8', 'WEB-3'], ['WEB-6', null]]);
});

test('the page, REST and get_timeline return the same timeline', function () {
    $expected = ($this->timeline)($this->bob, ['expand' => ['WEB-1']]);

    $this->actingAs($this->bob)->get(w('/projects/WEB/timeline?expand[]=WEB-1'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Projects/Timeline')
        ->where('timeline.rows', $expected['rows'])
        ->where('timeline.arrows', $expected['arrows'])
        ->where('can.edit', true));

    apiAs($this->bob);
    $this->getJson('/api/v1/projects/web/timeline?expand[]=WEB-1')->assertOk()->assertJsonPath('data', $expected);

    PmServer::tool(GetTimeline::class, ['project' => 'WEB', 'expand' => ['WEB-1']])->assertOk()
        ->assertSee(['WEB timeline', 'WEB-2'])->assertDontSee('OPS');
});

test('a Viewer reads the timeline but may not drag', function () {
    $vic = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);

    $this->actingAs($vic)->get(w('/projects/WEB/timeline'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('can.edit', false));
});

test('expand takes at most 50 keys', function () {
    apiAs($this->bob);
    $this->getJson('/api/v1/projects/WEB/timeline?'.http_build_query(['expand' => array_map(fn ($n) => "WEB-{$n}", range(1, 51))]))
        ->assertUnprocessable()->assertJsonValidationErrors('expand');
});
