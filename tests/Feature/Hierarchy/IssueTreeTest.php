<?php

use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\GetIssueTree;
use App\Mcp\Tools\GetProject;
use App\Models\Issue;
use App\Models\User;
use App\Services\IssueService;
use App\Services\IssueTreeService;
use Illuminate\Support\Facades\DB;

// 9-R12: ancestors, children and the whole branch; get_issue_tree and GET /issues/{key}/tree.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    // WEB-1 Initiative > WEB-2 Epic > WEB-3 Story > WEB-4 Sub-task, and WEB-5 Task under the epic.
    makeIssue($this->web, $this->ann, ['title' => 'Grow', 'type' => 'initiative']);
    makeIssue($this->web, $this->ann, ['title' => 'Checkout', 'parent' => 'WEB-1']);
    makeIssue($this->web, $this->ann, ['title' => 'Pay', 'type' => 'story', 'parent' => 'WEB-2', 'story_points' => 5, 'assignee' => 'ann@example.com']);
    makeIssue($this->web, $this->ann, ['title' => 'Button', 'parent' => 'WEB-3', 'status' => 'Done']);
    makeIssue($this->web, $this->ann, ['title' => 'Receipt', 'parent' => 'WEB-2']);
    $this->tree = app(IssueTreeService::class);
});

function treeIssue(string $key): Issue
{
    return app(IssueService::class)->resolve(test()->ann, $key);
}

test('ancestors run from the top down; children are the direct ones, by rank', function () {
    expect(collect($this->tree->ancestors(treeIssue('WEB-4'), $this->ann))->map->key->all())->toBe(['WEB-1', 'WEB-2', 'WEB-3'])
        ->and($this->tree->ancestors(treeIssue('WEB-1'), $this->ann))->toBe([])
        ->and($this->tree->children(treeIssue('WEB-2'), $this->ann)->map->key->all())->toBe(['WEB-3', 'WEB-5']);
});

test('a three-level branch from the epic, over REST and MCP', function () {
    apiAs($this->ann);
    $expected = [
        'ancestors' => [['key' => 'WEB-1', 'title' => 'Grow', 'type' => 'Initiative', 'level' => 2]],
        'root' => [
            'key' => 'WEB-2', 'title' => 'Checkout', 'type' => 'Epic', 'level' => 1, 'status' => 'To Do', 'assignee' => null, 'story_points' => null, 'estimate' => null,
            'rollup' => ['children' => 2, 'done' => 0, 'percent' => 0, 'points' => ['total' => 5, 'done' => 0], 'estimate' => ['unit' => 'points', 'total' => 5, 'done' => 0], 'due' => ['earliest' => null, 'latest' => null]],
            'children' => [
                [
                    'key' => 'WEB-3', 'title' => 'Pay', 'type' => 'Story', 'level' => 0, 'status' => 'To Do',
                    'assignee' => ['id' => $this->ann->id, 'name' => $this->ann->name, 'email' => 'ann@example.com'], 'story_points' => 5, 'estimate' => 5,
                    'rollup' => ['children' => 1, 'done' => 1, 'percent' => 100, 'points' => ['total' => 0, 'done' => 0], 'estimate' => ['unit' => 'points', 'total' => 0, 'done' => 0], 'due' => ['earliest' => null, 'latest' => null]],
                    'children' => [[
                        'key' => 'WEB-4', 'title' => 'Button', 'type' => 'Sub-task', 'level' => -1, 'status' => 'Done', 'assignee' => null, 'story_points' => null, 'estimate' => null,
                        'rollup' => ['children' => 0, 'done' => 0, 'percent' => 0, 'points' => ['total' => 0, 'done' => 0], 'estimate' => ['unit' => 'points', 'total' => 0, 'done' => 0], 'due' => ['earliest' => null, 'latest' => null]],
                        'children' => [],
                    ]],
                ],
                [
                    'key' => 'WEB-5', 'title' => 'Receipt', 'type' => 'Task', 'level' => 0, 'status' => 'To Do', 'assignee' => null, 'story_points' => null, 'estimate' => null,
                    'rollup' => ['children' => 0, 'done' => 0, 'percent' => 0, 'points' => ['total' => 0, 'done' => 0], 'estimate' => ['unit' => 'points', 'total' => 0, 'done' => 0], 'due' => ['earliest' => null, 'latest' => null]],
                    'children' => [],
                ],
            ],
        ],
        'truncated' => false,
    ];

    expect($this->getJson('/api/v1/issues/WEB-2/tree')->assertOk()->json('data'))->toEqual($expected);
    PmServer::tool(GetIssueTree::class, ['issue' => 'web-2'])->assertOk()->assertSee(['WEB-2', '4 issues', 'WEB-4']);
});

test('the limit cuts the branch breadth-first and says so', function () {
    $tree = $this->tree->tree(treeIssue('WEB-1'), $this->ann, 2);

    expect($tree['truncated'])->toBeTrue()
        ->and($tree['root']['children'][0]['key'])->toBe('WEB-2')
        ->and(collect($tree['root']['children'][0]['children'])->pluck('key')->all())->toBe(['WEB-3'])
        // The rollup still counts every visible child, cut or not.
        ->and($tree['root']['children'][0]['rollup']['children'])->toBe(2)
        ->and($this->tree->tree(treeIssue('WEB-1'), $this->ann, 4)['truncated'])->toBeFalse();
});

test('constant query count per level, whatever the branch size', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->tree->tree(treeIssue('WEB-1'), $this->ann);

        return count(DB::getQueryLog());
    };
    $small = $count();
    foreach (range(1, 6) as $i) {
        $story = makeIssue($this->web, $this->ann, ['title' => "S{$i}", 'type' => 'story', 'parent' => 'WEB-2', 'assignee' => 'ann@example.com']);
        makeIssue($this->web, $this->ann, ['title' => "T{$i}", 'parent' => $story->key]);
    }

    expect($count())->toBe($small);
});

test('an unknown key is a 404 listing nothing hidden', function () {
    apiAs($this->ann);
    $this->getJson('/api/v1/issues/WEB-99/tree')->assertNotFound()->assertJsonPath('errors.issue.0', "Issue WEB-99 was not found. Search the project's issues to find the right key.");
});

test('project show and get_project list the workspace\'s issue types, highest level first; fields can drop them', function () {
    apiAs($this->ann);
    $types = $this->getJson('/api/v1/projects/WEB')->assertOk()->json('data.issue_types');

    expect(collect($types)->pluck('name')->all())->toBe(['Initiative', 'Epic', 'Story', 'Task', 'Bug', 'Sub-task'])
        ->and($types[0])->toBe(['name' => 'Initiative', 'key' => 'initiative', 'level' => 2, 'icon' => 'Flag', 'color' => 'sand']);
    $this->getJson('/api/v1/projects/WEB?fields=name')->assertOk()->assertJsonMissingPath('data.issue_types');
    $this->getJson('/api/v1/projects')->assertOk()->assertJsonMissingPath('data.0.issue_types');
    PmServer::tool(GetProject::class, ['project' => 'WEB', 'fields' => 'issue_types'])->assertOk()->assertSee(['"issue_types"', 'Sub-task']);
});

test('an Initiative\'s children are grouped by project, then by rank in each, on the issue and the tree; stable after a re-rank', function () {
    $ops = makeProject($this->ann, 'OPS');
    makeIssue($ops, $this->ann, ['title' => 'Ops A', 'parent' => 'WEB-1']);
    makeIssue($ops, $this->ann, ['title' => 'Ops B', 'parent' => 'WEB-1']);
    makeIssue($this->web, $this->ann, ['title' => 'Web two', 'parent' => 'WEB-1']);
    // Ranks only compare inside one project: interleave them across projects.
    $rank = fn (string $key, int $rank) => treeIssue($key)->forceFill(['rank' => $rank])->saveQuietly();
    $rank('OPS-1', 10);
    $rank('WEB-2', 20);
    $rank('OPS-2', 30);
    $rank('WEB-6', 5);
    $keys = fn () => [
        $this->tree->children(treeIssue('WEB-1'), $this->ann)->map->key->all(),
        collect($this->tree->tree(treeIssue('WEB-1'), $this->ann)['root']['children'])->pluck('key')->all(),
    ];

    expect($keys())->toBe([['WEB-6', 'WEB-2', 'OPS-1', 'OPS-2'], ['WEB-6', 'WEB-2', 'OPS-1', 'OPS-2']]);
    $rank('OPS-2', 1);
    expect($keys())->toBe([['WEB-6', 'WEB-2', 'OPS-2', 'OPS-1'], ['WEB-6', 'WEB-2', 'OPS-2', 'OPS-1']]);
});

test('get_issue_tree\'s summary counts the nodes the reader gets', function () {
    apiAs($this->ann);
    $text = fn (string $key) => (fn () => json_encode($this->content()))->call(PmServer::tool(GetIssueTree::class, ['issue' => $key]));

    expect($text('WEB-1'))->toContain('5 issues in this branch')
        ->and($text('WEB-3'))->toContain('2 issues in this branch')
        ->and($text('WEB-4'))->toContain('1 issues in this branch');
});

test('a single issue lists at most 100 children and says when more exist; hidden children never turn it on', function () {
    $ops = makeProject($this->ann, 'OPS');
    $epic = treeIssue('WEB-2');
    // Copies of WEB-5 (a Task under the epic) with new numbers: 1 + $n children of WEB-2 besides WEB-3.
    $copy = function (Issue $from, int $n) {
        $next = Issue::withTrashed()->where('project_id', $from->project_id)->max('number');
        foreach (range(1, $n) as $i) {
            $from->replicate()->forceFill(['number' => $next + $i, 'rank' => ($next + $i) * 1024])->saveQuietly();
        }
    };
    $read = fn () => [$this->getJson('/api/v1/issues/WEB-2')->assertOk()->json('data'), mcpJson($this->token, 'get_issue', ['issue' => 'WEB-2'])];
    [, $this->token] = makeAgent($this->ann);
    apiAs($this->ann);

    // Exactly 100: WEB-3, WEB-5 and 98 copies.
    $copy(treeIssue('WEB-5'), 98);
    foreach ($read() as $data) {
        expect([count($data['children']), $data['children_truncated'], $data['rollup']['children']])->toBe([100, false, 100]);
    }
    // Hidden ones (in OPS, for an agent limited to WEB) never count.
    $hiddenChild = makeIssue($ops, $this->ann, ['title' => 'Hidden', 'type' => 'epic']);
    $hiddenChild->forceFill(['parent_id' => $epic->id])->saveQuietly();
    [, $scoped] = makeAgent($this->ann, projects: ['WEB']);
    $scopedData = mcpJson($scoped, 'get_issue', ['issue' => 'WEB-2']);
    expect([count($scopedData['children']), $scopedData['children_truncated'], $scopedData['rollup']['children']])->toBe([100, false, 100]);

    // 101 visible: the reader with OPS.
    $this->flushHeaders();
    app('auth')->forgetGuards();
    apiAs($this->ann);
    foreach ($read() as $data) {
        expect([count($data['children']), $data['children_truncated'], $data['rollup']['children']])->toBe([100, true, 101]);
    }
    // Lists don't carry it.
    $this->getJson('/api/v1/projects/WEB/issues')->assertOk()->assertJsonMissingPath('data.0.children_truncated');
});
