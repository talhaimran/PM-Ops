<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\User;
use App\Services\IssueService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;

// 9-R6, 9-R7, 9-D2, Review Focus 2: one parent field, one level above, through every write path.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    // WEB-1 Initiative, WEB-2 Epic, WEB-3 Story, WEB-4 Sub-task: one branch.
    $this->initiative = makeIssue($this->web, $this->ann, ['title' => 'Grow', 'type' => 'initiative']);
    $this->epic = makeIssue($this->web, $this->ann, ['title' => 'Checkout', 'parent' => 'WEB-1']);
    $this->story = makeIssue($this->web, $this->ann, ['title' => 'Pay', 'type' => 'story', 'parent' => 'WEB-2']);
    $this->sub = makeIssue($this->web, $this->ann, ['title' => 'Button', 'parent' => 'WEB-3']);
});

function webParents(): array
{
    return Issue::withTrashed()->orderBy('id')->get(['id', 'issue_type_id', 'parent_id', 'version'])->toArray();
}

test('a whole branch: Initiative > Epic > Story > Sub-task, each picking the type one level down; epic is the nearest epic', function () {
    apiAs($this->ann);

    expect([$this->epic->issueType->name, $this->story->parent_id, $this->sub->issueType->name])->toBe(['Epic', $this->epic->id, 'Sub-task']);
    $this->getJson('/api/v1/issues/WEB-4')->assertOk()->assertJsonPath('data.parent.key', 'WEB-3')->assertJsonPath('data.epic.key', 'WEB-2');
    $this->getJson('/api/v1/issues/WEB-3')->assertOk()->assertJsonPath('data.parent.key', 'WEB-2')->assertJsonPath('data.epic.key', 'WEB-2')
        ->assertJsonPath('data.subtasks.0.key', 'WEB-4');
    $this->getJson('/api/v1/issues/WEB-2')->assertOk()->assertJsonPath('data.parent.key', 'WEB-1')->assertJsonPath('data.epic', null)
        ->assertJsonPath('data.subtasks.0.key', 'WEB-3')->assertJsonPath('data.epic_issues.0.key', 'WEB-3');
    // Without a type, the default sits one level below the parent.
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'parent' => 'WEB-2'])->assertCreated()->assertJsonPath('data.type', 'Task');
});

test('9-R6: a parent must be exactly one level up; nothing is saved', function () {
    apiAs($this->ann);
    $before = webParents();
    $fail = fn (array $data, string $field, string $message) => $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', ...$data])
        ->assertUnprocessable()->assertJsonPath("errors.{$field}.0", $message);

    $fail(['type' => 'story', 'parent' => 'WEB-3'], 'parent', 'WEB-3 is a Story (level 0). A Story\'s parent must be at level 1: Epic.');
    $fail(['type' => 'subtask', 'parent' => 'WEB-2'], 'parent', 'WEB-2 is an Epic (level 1). A Sub-task\'s parent must be at level 0: Story, Task, Bug.');
    $fail(['type' => 'epic', 'parent' => 'WEB-3'], 'parent', 'WEB-3 is a Story (level 0). An Epic\'s parent must be at level 2: Initiative.');
    $fail(['type' => 'initiative', 'parent' => 'WEB-1'], 'parent', 'Initiatives can\'t have a parent.');
    $fail(['parent' => 'WEB-4'], 'parent', 'WEB-4 is a Sub-task (level −1). Sub-tasks can\'t have child issues.');
    $this->patchJson('/api/v1/issues/WEB-3', ['parent' => 'WEB-3', 'version' => 1])->assertUnprocessable()->assertJsonPath('errors.parent.0', 'An issue cannot be its own parent.');

    expect(webParents())->toEqual($before);
});

test('9-R6: a retype keeps its parent and children fitting', function () {
    apiAs($this->ann);
    $before = webParents();

    $this->patchJson('/api/v1/issues/WEB-3', ['type' => 'epic', 'version' => 1])->assertUnprocessable()
        ->assertJsonPath('errors.type.0', 'WEB-3 has child issues at level −1, so it must stay at level 0.');
    $this->patchJson('/api/v1/issues/WEB-2', ['type' => 'initiative', 'parent' => null, 'version' => 1])->assertUnprocessable()
        ->assertJsonPath('errors.type.0', 'WEB-2 has child issues at level 0, so it must stay at level 1.');
    $this->patchJson('/api/v1/issues/WEB-4', ['type' => 'task', 'version' => 1])->assertUnprocessable()
        ->assertJsonPath('errors.parent.0', 'WEB-4 is under WEB-3 (a Story, level 0), so its type must be at level −1: Sub-task. Send parent with the type to move it.');
    expect(webParents())->toEqual($before);

    // Same level is fine; so is a new parent sent with the type.
    $this->patchJson('/api/v1/issues/WEB-3', ['type' => 'bug', 'version' => 1])->assertOk();
    $this->patchJson('/api/v1/issues/WEB-4', ['type' => 'task', 'parent' => 'WEB-2', 'version' => 1])->assertOk()->assertJsonPath('data.parent.key', 'WEB-2');
});

test('9-D2: epic is parent for a level 1 key only; both together are refused; epic: null clears the parent', function () {
    apiAs($this->ann);
    $task = makeIssue($this->web, $this->ann);

    $this->patchJson("/api/v1/issues/{$task->key}", ['epic' => 'WEB-2', 'version' => 1])->assertOk()->assertJsonPath('data.parent.key', 'WEB-2')->assertJsonPath('data.epic.key', 'WEB-2');
    $this->patchJson("/api/v1/issues/{$task->key}", ['epic' => 'WEB-3', 'version' => 2])->assertUnprocessable()->assertJsonPath('errors.epic.0', 'WEB-3 is a Story, not an epic.');
    $this->patchJson("/api/v1/issues/{$task->key}", ['epic' => 'WEB-2', 'parent' => 'WEB-2', 'version' => 2])->assertUnprocessable()->assertJsonPath('errors.epic.0', 'Send parent only.');
    $this->patchJson("/api/v1/issues/{$task->key}", ['epic' => null, 'version' => 2])->assertOk()->assertJsonPath('data.parent', null);
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'y', 'epic' => 'WEB-2'])->assertCreated()->assertJsonPath('data.type', 'Task')->assertJsonPath('data.parent.key', 'WEB-2');
});

test('9-R7: only an Initiative parents across projects; a hidden or unknown key reads the same', function () {
    apiAs($this->ann);
    makeIssue($this->ops, $this->ann, ['title' => 'Ops initiative', 'type' => 'initiative']);
    makeIssue($this->ops, $this->ann, ['title' => 'Ops epic', 'parent' => 'OPS-1']);

    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'Cross epic', 'parent' => 'OPS-1'])->assertCreated()
        ->assertJsonPath('data.type', 'Epic')->assertJsonPath('data.parent.key', 'OPS-1');
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'parent' => 'OPS-2'])->assertUnprocessable()
        ->assertJsonPath('errors.parent.0', 'OPS-2 is in another project. Only Initiatives can be parents across projects.');

    $bob = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    joinWorkspace($bob);
    apiAs($bob);
    foreach (['OPS-1', 'OPS-99', 'ZZZ-1'] as $key) {
        $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'parent' => $key])->assertUnprocessable()
            ->assertJsonPath('errors.parent.0', "Issue \"{$key}\" was not found.");
    }
});

test('MCP: parent and the epic alias follow the same rules', function () {
    [, $token] = makeAgent($this->ann);
    $mcp = fn (string $tool, array $args) => asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]])
        ->assertOk()->json('result');

    expect($mcp('create_issue', ['project' => 'WEB', 'title' => 'Via MCP', 'parent' => 'WEB-3'])['content'][0]['text'])->toContain('WEB-5');
    expect(Issue::where('title', 'Via MCP')->sole())->parent_id->toBe($this->story->id)->issueType->name->toBe('Sub-task');
    expect($mcp('update_issue', ['issue' => 'WEB-5', 'epic' => 'WEB-3', 'version' => 1]))->isError->toBeTrue()
        ->and($mcp('update_issue', ['issue' => 'WEB-5', 'epic' => 'WEB-3', 'version' => 1])['content'][0]['text'])->toContain('WEB-3 is a Story, not an epic.');
});

test('a Viewer and a read-level agent cannot set a parent', function () {
    $vic = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);
    joinWorkspace($vic);
    $task = makeIssue($this->web, $this->ann);
    $before = webParents();

    $this->actingAs($vic)->patch(w("/issues/{$task->key}"), ['parent' => 'WEB-2', 'version' => 1])->assertForbidden();
    [, $token] = makeAgent($this->ann, AgentLevel::Read);
    asToken($token)->patchJson("/api/v1/issues/{$task->key}", ['parent' => 'WEB-2', 'version' => 1])->assertForbidden();

    expect(webParents())->toEqual($before);
});

test('REST bulk create and update: one bad parent and nothing is saved; a good bulk re-parent works', function () {
    apiAs($this->ann);
    $a = makeIssue($this->web, $this->ann);
    $b = makeIssue($this->web, $this->ann);
    $before = webParents();

    $this->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => $a->key, 'version' => 1, 'parent' => 'WEB-2'], ['key' => $b->key, 'version' => 1, 'parent' => 'WEB-3']]])
        ->assertUnprocessable()->assertJsonPath('errors', fn ($e) => str_contains(json_encode($e), 'A Task\'s parent must be at level 1'));
    $this->postJson('/api/v1/projects/WEB/issues/bulk', ['issues' => [['title' => 'ok', 'parent' => 'WEB-2'], ['title' => 'bad', 'type' => 'task', 'parent' => 'WEB-1']]])->assertUnprocessable();
    expect(webParents())->toEqual($before);

    $this->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => $b->key, 'version' => 1, 'parent' => 'WEB-2'], ['key' => $a->key, 'version' => 1, 'epic' => 'WEB-2']]])->assertOk();
    expect([$a->fresh()->parent_id, $b->fresh()->parent_id])->toBe([$this->epic->id, $this->epic->id]);
});

test('Undo of a parent change is refused once the old parent no longer fits, and saves nothing', function () {
    $other = makeIssue($this->web, $this->ann, ['title' => 'Other epic', 'type' => 'epic']);
    $this->actingAs($this->ann)->patch(w('/issues/WEB-3'), ['parent' => $other->key, 'version' => 1])->assertSessionHasNoErrors();
    $undo = session('undo');
    expect($undo['data']['parent'])->toBe('WEB-2');
    // The old parent (now childless) becomes an Initiative.
    app(IssueService::class)->update($this->epic->fresh(), $this->ann, ['type' => 'initiative', 'parent' => null]);
    $before = webParents();

    $this->actingAs($this->ann)->patch(w('/issues/WEB-3'), $undo['data'])
        ->assertSessionHasErrors(['parent' => 'WEB-2 is an Initiative (level 2). A Story\'s parent must be at level 1: Epic.']);
    expect(webParents())->toEqual($before);
});

test('CSV import reads the Epic column as Parent, under the same rules', function () {
    $upload = function (string $csv) {
        $this->actingAs($this->ann)->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)])->assertSessionHasNoErrors();

        return Cache::get("pm:import:{$this->ws->id}:{$this->ann->id}:{$this->web->id}")['id'];
    };
    $id = $upload("Title,Epic\nUnder epic,WEB-2\nUnder story,WEB-3\n");
    $this->actingAs($this->ann)->post(w('/projects/WEB/import/preview'), ['mapping' => ['title' => 0, 'epic' => 1], 'upload' => $id]);
    expect(session('import_preview')['errors'])->toBe([['row' => 3, 'message' => 'WEB-3 is a Story, not an epic.']]);

    $id = $upload("Title,Epic,Parent\nUnder epic,WEB-2,\nSub,,WEB-3\n");
    $this->actingAs($this->ann)->post(w('/projects/WEB/import'), ['mapping' => ['title' => 0, 'epic' => 1, 'parent' => 2], 'upload' => $id])->assertSessionHasNoErrors();
    expect(Issue::where('title', 'Under epic')->sole())->parent_id->toBe($this->epic->id)->issueType->name->toBe('Task')
        ->and(Issue::where('title', 'Sub')->sole())->parent_id->toBe($this->story->id)->issueType->name->toBe('Sub-task');
});

test('9-R14: clone with subtasks copies the direct children in the same project; a level 0 issue cloned alone has no parent', function () {
    makeIssue($this->ops, $this->ann, ['title' => 'Ops epic', 'parent' => 'WEB-1']);
    $issues = app(IssueService::class);

    $clone = $issues->clone($this->initiative->fresh(), $this->ann, subtasks: true);
    expect(Issue::where('parent_id', $clone->id)->pluck('title')->all())->toBe(['Checkout']);

    $story = $issues->clone($this->story->fresh(), $this->ann);
    expect($story->parent_id)->toBeNull()->and($story->issueType->name)->toBe('Story');
});

test('9-R13 (PR 90): the epic filter keeps matching the epic\'s sub-tasks too; parent stays direct', function () {
    apiAs($this->ann);
    $keys = fn (string $query) => collect($this->getJson("/api/v1/projects/WEB/issues?{$query}&sort=key")->assertOk()->json('data'))->pluck('key')->all();

    expect($keys('epic=WEB-2'))->toBe(['WEB-3', 'WEB-4'])
        ->and($keys('parent=WEB-2'))->toBe(['WEB-3']);
});
