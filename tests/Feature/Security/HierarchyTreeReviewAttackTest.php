<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\GetIssueTree;
use App\Mcp\Tools\GetProject;
use App\Mcp\Tools\SearchIssues;
use App\Models\IssueType;
use App\Models\User;
use App\Services\IssueService;
use App\Services\IssueTreeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/* Step 9 PR 3 review: attacks on the tree, rollups, ancestors and children. A failing test is a finding; production code is not changed here. */

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    // WEB-1 Initiative; WEB-2, WEB-3 visible epics; OPS-1, OPS-2 epics in OPS (hidden from Bob), OPS-3 a story under OPS-1.
    makeIssue($this->web, $this->ann, ['title' => 'Grow', 'type' => 'initiative']);
    makeIssue($this->web, $this->ann, ['title' => 'Web epic', 'parent' => 'WEB-1', 'story_points' => 3, 'due_date' => '2027-01-10']);
    makeIssue($this->ops, $this->ann, ['title' => 'SECRET one', 'parent' => 'WEB-1', 'story_points' => 40, 'due_date' => '2026-12-15', 'status' => 'Done']);
    makeIssue($this->ops, $this->ann, ['title' => 'SECRET two', 'parent' => 'WEB-1', 'story_points' => 7, 'due_date' => '2028-06-01']);
    makeIssue($this->ops, $this->ann, ['title' => 'SECRET story', 'type' => 'story', 'parent' => 'OPS-1']);
    makeIssue($this->web, $this->ann, ['title' => 'Web epic two', 'parent' => 'WEB-1', 'story_points' => 2, 'due_date' => '2027-02-01']);
    // OPS-4 Initiative (hidden from Bob) with WEB-4, a WEB epic Bob can see, below it.
    makeIssue($this->ops, $this->ann, ['title' => 'SECRET initiative', 'type' => 'initiative']);
    makeIssue($this->web, $this->ann, ['title' => 'Web epic under a hidden initiative', 'parent' => 'OPS-4']);
    $this->bob = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);
});

function treeAttackSwitch(): void
{
    test()->flushHeaders();
    app('auth')->forgetGuards();
}

function treeAttackMcp(array $args): string
{
    return (fn () => json_encode($this->content()))->call(PmServer::tool(GetIssueTree::class, $args));
}

test('a hidden child never takes room under the cap, flips truncated, or adds to a rollup', function () {
    $tree = app(IssueTreeService::class);
    $root = app(IssueService::class)->resolve($this->bob, 'WEB-1');
    $branch = $tree->tree($root, $this->bob, 2);

    expect($branch['truncated'])->toBeFalse()
        ->and(collect($branch['root']['children'])->pluck('key')->all())->toBe(['WEB-2', 'WEB-3'])
        ->and($branch['root']['rollup'])->toEqual(['children' => 2, 'done' => 0, 'percent' => 0, 'points' => ['total' => 5.0, 'done' => 0.0], 'estimate' => ['unit' => 'points', 'total' => 5.0, 'done' => 0.0], 'due' => ['earliest' => '2027-01-10', 'latest' => '2027-02-01']])
        ->and(json_encode($branch))->not->toContain('SECRET')->not->toContain('OPS-')
        // Ann sees all four, so the same cap cuts her branch.
        ->and($tree->tree(app(IssueService::class)->resolve($this->ann, 'WEB-1'), $this->ann, 2)['truncated'])->toBeTrue();
});

test('the tree tool\'s summary counts only what the reader sees', function () {
    apiAs($this->bob, AgentLevel::Read);
    PmServer::tool(GetIssueTree::class, ['issue' => 'WEB-1'])->assertOk()->assertSee('3 issues in this branch')->assertDontSee('SECRET');
});

test('an agent scoped to WEB reads WEB-1\'s tree without OPS, and OPS keys read like unknown ones', function () {
    apiAs($this->ann, AgentLevel::Read, ['WEB']);

    $this->getJson('/api/v1/issues/WEB-1/tree')->assertOk()->assertJsonCount(2, 'data.root.children')
        ->assertJsonPath('data.root.rollup.points.total', 5)->assertDontSee('SECRET')->assertDontSee('OPS-');
    $hidden = $this->getJson('/api/v1/issues/OPS-1/tree')->assertNotFound()->json();
    $unknown = $this->getJson('/api/v1/issues/OPS-404/tree')->assertNotFound()->json();
    expect(str_replace('OPS-1', 'OPS-404', json_encode($hidden)))->toBe(json_encode($unknown))
        ->and(str_replace('OPS-1', 'K', treeAttackMcp(['issue' => 'OPS-1'])))->toBe(str_replace('OPS-404', 'K', treeAttackMcp(['issue' => 'OPS-404'])));
});

test('a deleted issue\'s tree reads like an unknown key', function () {
    app(IssueService::class)->delete(app(IssueService::class)->resolve($this->ann, 'WEB-3'), $this->ann);
    apiAs($this->ann, AgentLevel::Read);

    $deleted = $this->getJson('/api/v1/issues/WEB-3/tree')->assertNotFound()->json();
    $unknown = $this->getJson('/api/v1/issues/WEB-404/tree')->assertNotFound()->json();
    expect(str_replace('WEB-3', 'WEB-404', json_encode($deleted)))->toBe(json_encode($unknown));
});

test('another workspace\'s key reads like an unknown key, on REST and MCP', function () {
    $cy = User::factory()->create();
    $beta = makeWorkspace($cy, 'beta');
    makeIssue(makeProject($cy, 'ZED'), $cy, ['title' => 'BETA-SECRET', 'type' => 'initiative']);
    useWorkspace($this->ws, $this->ann);
    apiAs($this->ann, AgentLevel::Read);

    $other = $this->getJson('/api/v1/issues/ZED-1/tree')->assertNotFound()->json();
    $unknown = $this->getJson('/api/v1/issues/ZED-404/tree')->assertNotFound()->json();
    expect(str_replace('ZED-1', 'ZED-404', json_encode($other)))->toBe(json_encode($unknown))
        ->and(str_replace('ZED-1', 'K', treeAttackMcp(['issue' => 'ZED-1'])))->toBe(str_replace('ZED-404', 'K', treeAttackMcp(['issue' => 'ZED-404'])))
        ->and($beta->id)->not->toBe($this->ws->id);
});

test('a deleted epic in the middle of a chain ends the breadcrumb; the Initiative above it is not shown', function () {
    $issues = app(IssueService::class);
    $story = makeIssue($this->web, $this->ann, ['title' => 'Story', 'type' => 'story', 'parent' => 'WEB-2']);
    $issues->delete($issues->resolve($this->ann, 'WEB-2'), $this->ann);
    apiAs($this->bob, AgentLevel::Read);

    $this->getJson("/api/v1/issues/{$story->key}")->assertOk()->assertJsonPath('data.ancestors', []);
    $this->getJson("/api/v1/issues/{$story->key}/tree")->assertOk()->assertJsonPath('data.ancestors', [])->assertDontSee('Grow');
    // And the deleted epic is not counted under WEB-1.
    $this->getJson('/api/v1/issues/WEB-1')->assertOk()->assertJsonPath('data.rollup.children', 1)->assertJsonPath('data.rollup.points.total', 2);
});

test('read-only tokens and suspended workspaces still read the tree', function () {
    $this->ws->forceFill(['suspended_at' => now()])->save();
    apiAs($this->bob, AgentLevel::Read);

    $this->getJson('/api/v1/issues/WEB-1/tree')->assertOk()->assertJsonCount(2, 'data.root.children');
    PmServer::tool(GetIssueTree::class, ['issue' => 'WEB-1'])->assertOk()->assertSee('3 issues');
});

test('parent and epic filters naming a hidden key match nothing, not even its visible children, and answer exactly like an unknown key', function () {
    apiAs($this->bob, AgentLevel::Read);

    foreach (['parent', 'epic'] as $field) {
        $hidden = $this->getJson("/api/v1/issues?{$field}=OPS-4")->assertOk()->assertJsonCount(0, 'data')->json();
        $unknown = $this->getJson("/api/v1/issues?{$field}=OPS-404")->assertOk()->json();
        expect(str_replace('OPS-4', 'OPS-404', json_encode($hidden)))->toBe(json_encode($unknown));

        $mcp = fn (string $key) => str_replace($key, 'K', (fn () => json_encode($this->content()))->call(PmServer::tool(SearchIssues::class, ['filter' => [$field => [$key]]])));
        expect($mcp('OPS-4'))->toBe($mcp('OPS-404'))->not->toContain('SECRET');
    }
});

test('get_project and project show list only the token\'s workspace\'s issue types', function () {
    $cy = User::factory()->create();
    $beta = makeWorkspace($cy, 'beta');
    IssueType::create(['workspace_id' => $beta->id, 'name' => 'BetaOnlyType', 'icon' => 'Star', 'color' => 'teal', 'level' => 0]);
    useWorkspace($this->ws, $this->ann);
    apiAs($this->ann, AgentLevel::Read);

    $names = collect($this->getJson('/api/v1/projects/WEB')->assertOk()->json('data.issue_types'))->pluck('name')->all();
    expect($names)->toBe(['Initiative', 'Epic', 'Story', 'Task', 'Bug', 'Sub-task']);
    PmServer::tool(GetProject::class, ['project' => 'WEB'])->assertOk()->assertSee('Sub-task')->assertDontSee('BetaOnlyType');
});

test('the single issue GET and the tree cost the same queries for 3 or 9 children, across projects', function () {
    apiAs($this->ann, AgentLevel::Read);
    $count = function (string $url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    $count('/api/v1/issues/WEB-1'); // warm up: the first request writes the token's last use
    foreach (['WEB-2', 'OPS-3'] as $key) {
        app(IssueService::class)->update(app(IssueService::class)->resolve($this->ann, $key), (clone $this->ann)->withAccessToken(null), ['assignee' => $this->ann->email]);
    }
    $small = [$count('/api/v1/issues/WEB-1'), $count('/api/v1/issues/WEB-1/tree')];
    foreach (range(1, 3) as $i) {
        makeIssue($this->web, $this->ann, ['title' => "W{$i}", 'parent' => 'WEB-1', 'assignee' => $this->ann->email]);
        $epic = makeIssue($this->ops, $this->ann, ['title' => "O{$i}", 'parent' => 'WEB-1', 'assignee' => $this->ann->email]);
        makeIssue($this->ops, $this->ann, ['title' => "OS{$i}", 'type' => 'story', 'parent' => $epic->key, 'assignee' => $this->ann->email]);
    }

    expect([$count('/api/v1/issues/WEB-1'), $count('/api/v1/issues/WEB-1/tree')])->toBe($small);
});
