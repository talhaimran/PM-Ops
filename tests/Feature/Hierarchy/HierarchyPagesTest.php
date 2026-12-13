<?php

use App\Enums\ProjectRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// Step 9 PR 5: what the issue page carries for the breadcrumb and Child issues panel, and the parent picker's candidates.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->acme = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS', 'Ops');
    // WEB-1 Initiative, WEB-2 Epic under it, WEB-3 Story, WEB-4 Task, WEB-5 Sub-task of WEB-3.
    makeIssue($this->web, $this->ann, ['title' => 'Grow', 'type' => 'initiative']);
    makeIssue($this->web, $this->ann, ['title' => 'Checkout', 'parent' => 'WEB-1']);
    makeIssue($this->web, $this->ann, ['title' => 'Pay', 'type' => 'story', 'parent' => 'WEB-2', 'story_points' => 5]);
    makeIssue($this->web, $this->ann, ['title' => 'Receipt']);
    makeIssue($this->web, $this->ann, ['title' => 'Button', 'parent' => 'WEB-3']);
    $this->bob = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);
    asWorkspaceMember($this->bob);
});

function parentOptions(User $who, string $key, string $q = '')
{
    return test()->actingAs($who)->getJson(w("/issues/{$key}/parent-options".($q === '' ? '' : '?q='.urlencode($q))));
}

test('the issue page carries ancestors, children and the rollup', function () {
    $this->actingAs($this->ann)->get(w('/issues/WEB-3'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('issue.ancestors', fn ($a) => collect($a)->pluck('key')->all() === ['WEB-1', 'WEB-2'])
        ->where('issue.children.0.key', 'WEB-5')
        ->where('issue.rollup.children', 1));
});

test('a child in a project the reader cannot see is not in the panel, the rollup or the breadcrumb', function () {
    // OPS epic under the WEB Initiative; a WEB epic under an OPS Initiative.
    makeIssue($this->ops, $this->ann, ['title' => 'Nope epic', 'parent' => 'WEB-1', 'story_points' => 8]);
    makeIssue($this->ops, $this->ann, ['title' => 'Nope goal', 'type' => 'initiative']);
    makeIssue($this->web, $this->ann, ['title' => 'Orphaned epic', 'type' => 'epic', 'parent' => 'OPS-2']);

    $this->actingAs($this->ann)->get(w('/issues/WEB-1'))->assertInertia(fn (Assert $p) => $p->where('issue.rollup.children', 2));

    $this->actingAs($this->bob)->get(w('/issues/WEB-1'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('issue.rollup.children', 1)->where('issue.rollup.points.total', 0)
        ->where('issue.children', fn ($c) => collect($c)->pluck('key')->all() === ['WEB-2']));
    $this->actingAs($this->bob)->get(w('/issues/WEB-6'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('issue.ancestors', [])->where('issue.parent', null));
    $json = json_encode($this->actingAs($this->bob)->get(w('/issues/WEB-1'))->original->getData());
    expect($json)->not->toContain('Nope');
});

test('a viewer can read the page but is not allowed to add children', function () {
    $this->actingAs($this->bob)->get(w('/issues/WEB-2'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('can.contribute', false));
    $this->actingAs($this->ann)->get(w('/issues/WEB-2'))->assertInertia(fn (Assert $p) => $p->where('can.contribute', true));
});

test('parent options: one level up, same project below level 2, matching key or title', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Billing', 'type' => 'epic']);
    makeIssue($this->ops, $this->ann, ['title' => 'Ops epic', 'type' => 'epic']);
    makeIssue($this->ops, $this->ann, ['title' => 'Ops goal', 'type' => 'initiative']);

    // A Story (level 0) takes epics of its own project only.
    expect(parentOptions($this->ann, 'WEB-4')->assertOk()->json('data.*.key'))->toBe(['WEB-2', 'WEB-6']);
    expect(parentOptions($this->ann, 'WEB-4', 'bill')->json('data.*.key'))->toBe(['WEB-6']);
    expect(parentOptions($this->ann, 'WEB-4', 'web-2')->json('data.*.key'))->toBe(['WEB-2']);
    // An Epic takes Initiatives from any project of the workspace.
    expect(parentOptions($this->ann, 'WEB-2')->json('data.*.key'))->toBe(['WEB-1', 'OPS-2']);
    // A Sub-task takes level 0 issues of its project; an Initiative has no level above.
    expect(parentOptions($this->ann, 'WEB-5')->json('data.*.key'))->toBe(['WEB-3', 'WEB-4']);
    expect(parentOptions($this->ann, 'WEB-1')->json('data'))->toBe([]);
    expect(parentOptions($this->ann, 'WEB-4')->json('data.0'))->toBe(['key' => 'WEB-2', 'title' => 'Checkout', 'type' => 'Epic']);
});

test('parent options never offer what the reader cannot see, or another workspace', function () {
    makeIssue($this->ops, $this->ann, ['title' => 'Nope goal', 'type' => 'initiative']);
    expect(parentOptions($this->ann, 'WEB-2')->json('data.*.key'))->toBe(['WEB-1', 'OPS-1']);
    expect(parentOptions($this->bob, 'WEB-2')->json('data.*.key'))->toBe(['WEB-1']);

    $other = User::factory()->create();
    makeWorkspace($other, 'zeta');
    $zeta = makeProject($other, 'ZED', 'Zed');
    makeIssue($zeta, $other, ['title' => 'Elsewhere', 'type' => 'initiative']);
    useWorkspace($this->acme, $this->ann);
    expect(parentOptions($this->ann, 'WEB-2')->json('data.*.key'))->toBe(['WEB-1', 'OPS-1']);
    // A hidden or foreign issue is a 404, the same as a missing one.
    parentOptions($this->bob, 'OPS-1')->assertNotFound();
});

test('parent options show at most 20', function () {
    foreach (range(1, 22) as $i) {
        makeIssue($this->web, $this->ann, ['title' => "Epic {$i}", 'type' => 'epic']);
    }
    expect(parentOptions($this->ann, 'WEB-4')->json('data'))->toHaveCount(20);
});
