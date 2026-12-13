<?php

use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\IssueService;
use Illuminate\Support\Facades\Queue;

/* Step 9 PR 5 review: attacks on the parent picker's endpoint and the issue page's tree props. A failing test is a finding. */

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create();
    $this->acme = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS', 'Ops');
    makeIssue($this->web, $this->ann, ['title' => 'Grow', 'type' => 'initiative']);   // WEB-1
    makeIssue($this->web, $this->ann, ['title' => 'Checkout', 'parent' => 'WEB-1']);  // WEB-2 epic
    makeIssue($this->web, $this->ann, ['title' => 'Receipt']);                        // WEB-3 task
    makeIssue($this->ops, $this->ann, ['title' => 'SECRETGOAL', 'type' => 'initiative']); // OPS-1
    makeIssue($this->ops, $this->ann, ['title' => 'SECRETEPIC', 'type' => 'epic']);   // OPS-2
    $this->bob = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);
    asWorkspaceMember($this->bob);
});

function uiOptions(User $who, string $key, string $q = '')
{
    return test()->actingAs($who)->getJson(w("/issues/{$key}/parent-options".($q === '' ? '' : '?q='.urlencode($q))));
}

test('searching by a hidden key or title finds nothing for a reader without that project', function () {
    expect(uiOptions($this->ann, 'WEB-2', 'SECRETGOAL')->json('data.*.key'))->toBe(['OPS-1']);
    expect(uiOptions($this->bob, 'WEB-2', 'SECRETGOAL')->assertOk()->json('data'))->toBe([]);
    expect(uiOptions($this->bob, 'WEB-2', 'OPS-1')->json('data'))->toBe([]);
    expect(uiOptions($this->bob, 'WEB-2', 'ops-1')->json('data'))->toBe([]);
    expect(json_encode(uiOptions($this->bob, 'WEB-2')->json()))->not->toContain('SECRET')->not->toContain('OPS');
});

test('a hidden issue as the subject is the same 404 as a missing one', function () {
    $hidden = uiOptions($this->bob, 'OPS-2')->assertNotFound()->json();
    $missing = uiOptions($this->bob, 'OPS-99')->assertNotFound()->json();
    expect(json_encode($hidden))->not->toContain('SECRET');
    expect(array_keys($hidden))->toBe(array_keys($missing));
});

test('below level 2 candidates stay in the issue\'s own project', function () {
    // WEB-3 is a Task (level 0): OPS-2 is an Epic in another project and must not be offered.
    expect(uiOptions($this->ann, 'WEB-3')->json('data.*.key'))->toBe(['WEB-2']);
});

test('a deleted issue is never offered as a parent', function () {
    app(IssueService::class)->delete(app(IssueService::class)->resolve($this->ann, 'WEB-2'), $this->ann);
    expect(uiOptions($this->ann, 'WEB-3')->json('data'))->toBe([]);
});

test('LIKE wildcards in the query match literally', function () {
    expect(uiOptions($this->ann, 'WEB-3', '%')->json('data'))->toBe([]);
    expect(uiOptions($this->ann, 'WEB-3', '_')->json('data'))->toBe([]);
    expect(uiOptions($this->ann, 'WEB-3', 'Check%')->json('data'))->toBe([]);
    expect(uiOptions($this->ann, 'WEB-3', 'Check')->json('data.*.key'))->toBe(['WEB-2']);
});

test('a person outside the workspace, and a guest, get nothing', function () {
    $eve = User::factory()->create();
    makeWorkspace($eve, 'eve-ws');
    $this->actingAs($eve)->getJson(w('/issues/WEB-2/parent-options'))->assertStatus(404);
    auth()->forgetGuards();
    $this->app['auth']->forgetGuards();
    $this->getJson(w('/issues/WEB-2/parent-options'))->assertUnauthorized();
});

test('a viewer cannot save a parent through the same route the picker uses', function () {
    $this->actingAs($this->bob)->patchJson(w('/issues/WEB-3'), ['parent' => 'WEB-2', 'version' => 1])->assertForbidden();
});

test('the page for a viewer leaves a hidden child of a visible parent out of every prop', function () {
    makeIssue($this->ops, $this->ann, ['title' => 'SECRETKID', 'type' => 'story', 'parent' => 'OPS-2', 'story_points' => 99]);
    $page = $this->actingAs($this->bob)->get(w('/issues/WEB-1'))->assertOk();
    expect(json_encode($page->original->getData()))->not->toContain('SECRET')->not->toContain('OPS-');
});
