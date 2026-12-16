<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\GetIssueTree;
use App\Mcp\Tools\SearchIssues;
use App\Models\User;
use App\Services\IssueService;
use App\Services\IssueTreeService;
use App\Services\ProjectExportService;
use Illuminate\Support\Facades\DB;

/* Step 9 PR 3, Review Focus 1: rollups, breadcrumbs, children and the tree never show, count or hint at an issue the reader can't see. A failing test is a finding. */

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    // WEB-1 Initiative with WEB-2 (Epic, WEB) and OPS-1 (Epic, OPS-SECRET) below it.
    makeIssue($this->web, $this->ann, ['title' => 'Grow', 'type' => 'initiative']);
    makeIssue($this->web, $this->ann, ['title' => 'Web epic', 'parent' => 'WEB-1', 'story_points' => 3, 'due_date' => '2027-01-10']);
    makeIssue($this->ops, $this->ann, ['title' => 'OPS-SECRET epic', 'parent' => 'WEB-1', 'story_points' => 40, 'due_date' => '2026-12-15', 'status' => 'Done']);
    makeIssue($this->ops, $this->ann, ['title' => 'OPS-SECRET story', 'type' => 'story', 'parent' => 'OPS-1']);
    // OPS-3 Initiative with WEB-3 (Epic, WEB) below it, and a story under WEB-3.
    makeIssue($this->ops, $this->ann, ['title' => 'OPS-SECRET initiative', 'type' => 'initiative']);
    makeIssue($this->web, $this->ann, ['title' => 'Web epic two', 'parent' => 'OPS-3']);
    makeIssue($this->web, $this->ann, ['title' => 'Web story', 'type' => 'story', 'parent' => 'WEB-3']);
    // Bob sees WEB only, as a Viewer.
    $this->bob = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);
});

test('an Initiative\'s rollup, children and tree leave out children in a project the reader can\'t see', function () {
    $initiative = app(IssueService::class)->resolve($this->ann, 'WEB-1');
    expect(app(IssueTreeService::class)->rollup($initiative, $this->ann))->toMatchArray(['children' => 2, 'done' => 1, 'points' => ['total' => 43.0, 'done' => 40.0]]);

    // A Viewer, and Ann's own agent limited to WEB, read-only.
    foreach ([fn () => apiAs($this->bob, AgentLevel::Read), fn () => apiAs($this->ann, AgentLevel::Read, ['WEB'])] as $as) {
        $as();
        $expected = ['children' => 1, 'done' => 0, 'percent' => 0, 'points' => ['total' => 3, 'done' => 0], 'estimate' => ['unit' => 'points', 'total' => 3, 'done' => 0], 'due' => ['earliest' => '2027-01-10', 'latest' => '2027-01-10']];

        $this->getJson('/api/v1/issues/WEB-1')->assertOk()->assertJsonPath('data.rollup', $expected)
            ->assertJsonCount(1, 'data.children')->assertJsonCount(1, 'data.subtasks')->assertDontSee('OPS-');
        $this->getJson('/api/v1/issues/WEB-1/tree')->assertOk()->assertJsonPath('data.root.rollup', $expected)
            ->assertJsonCount(1, 'data.root.children')->assertJsonPath('data.truncated', false)->assertDontSee('OPS-');
        $this->getJson('/api/v1/issues?parent=WEB-1')->assertOk()->assertJsonCount(1, 'data')->assertDontSee('OPS-');
        $this->flushHeaders();
        app('auth')->forgetGuards();
    }
});

test('a WEB epic under an Initiative in a hidden project has no breadcrumb, parent or epic', function () {
    apiAs($this->bob, AgentLevel::Read);

    $this->getJson('/api/v1/issues/WEB-4')->assertOk()->assertJsonPath('data.ancestors', [['key' => 'WEB-3', 'title' => 'Web epic two', 'type' => 'Epic', 'level' => 1]])
        ->assertDontSee('OPS-');
    $this->getJson('/api/v1/issues/WEB-3')->assertOk()->assertJsonPath('data.ancestors', [])->assertJsonPath('data.parent', null)->assertDontSee('OPS-');
    $this->getJson('/api/v1/issues/WEB-4/tree')->assertOk()->assertJsonPath('data.ancestors.0.key', 'WEB-3')->assertJsonCount(1, 'data.ancestors')->assertDontSee('OPS-');
});

test('the tree of a hidden issue reads exactly like an unknown key, on REST and MCP', function () {
    apiAs($this->bob, AgentLevel::Read);
    $hidden = $this->getJson('/api/v1/issues/OPS-1/tree')->assertNotFound()->json();
    $unknown = $this->getJson('/api/v1/issues/OPS-404/tree')->assertNotFound()->json();
    expect(str_replace('OPS-1', 'OPS-404', json_encode($hidden)))->toBe(json_encode($unknown));

    $mcp = fn (string $key) => str_replace($key, 'KEY', (fn () => json_encode($this->content()))->call(PmServer::tool(GetIssueTree::class, ['issue' => $key])));
    expect($mcp('OPS-1'))->toBe($mcp('OPS-404'))->not->toContain('SECRET');
});

test('the parent filter reaches children in every project the reader can see, and a hidden key matches nothing', function () {
    apiAs($this->ann);
    expect(collect($this->getJson('/api/v1/issues?parent=WEB-1')->assertOk()->json('data'))->pluck('key')->sort()->values()->all())->toBe(['OPS-1', 'WEB-2']);

    $this->flushHeaders();
    app('auth')->forgetGuards();
    apiAs($this->bob, AgentLevel::Read);
    $this->getJson('/api/v1/issues?parent=OPS-3')->assertOk()->assertJsonCount(0, 'data');
});

test('a list of WEB epics under Initiatives in another project costs the same queries for 2 or 6 (REST, MCP, export), and never names a hidden parent', function () {
    $count = function (Closure $read): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    $add = function (int $n) {
        foreach (range(1, $n) as $i) {
            $initiative = makeIssue($this->ops, $this->ann, ['title' => "OPS-SECRET init {$i}", 'type' => 'initiative']);
            makeIssue($this->web, $this->ann, ['title' => "Web epic {$i}", 'parent' => $initiative->key]);
        }
    };
    $rest = fn () => $this->getJson('/api/v1/projects/WEB/issues?per_page=50')->assertOk();
    $mcp = fn () => PmServer::tool(SearchIssues::class, ['project' => 'WEB', 'per_page' => 50])->assertOk();

    apiAs($this->ann);
    $add(2);
    // Warm up: the first call also records the token's use.
    [$rest(), $mcp()];
    [$restSmall, $mcpSmall] = [$count($rest), $count($mcp)];
    $export = fn () => iterator_to_array(app(ProjectExportService::class)->stream($this->web, $this->ann), false);
    $export();
    $exportSmall = $count($export);
    $add(4);
    expect([$count($rest), $count($mcp), $count($export)])->toBe([$restSmall, $mcpSmall, $exportSmall]);
    $this->getJson('/api/v1/projects/WEB/issues?per_page=50')->assertOk()->assertSee('OPS-');

    $this->flushHeaders();
    app('auth')->forgetGuards();
    apiAs($this->bob, AgentLevel::Read);
    $this->getJson('/api/v1/projects/WEB/issues?per_page=50')->assertOk()->assertDontSee('OPS-');
    PmServer::tool(SearchIssues::class, ['project' => 'WEB', 'per_page' => 50])->assertOk()->assertDontSee('OPS-');
    $this->actingAs($this->bob);
    expect(implode('', iterator_to_array(app(ProjectExportService::class)->stream($this->web, $this->bob), false)))->not->toContain('OPS-');
});
