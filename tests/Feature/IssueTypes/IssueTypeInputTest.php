<?php

use App\Models\IssueType;
use App\Models\User;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\VersionService;

// 9-R2, 9-R3, 9-R13, 9-D1, 9-D2: issue types are workspace rows; input by name or key, output by name.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
});

const BUILT_IN_NAMES = 'Initiative, Epic, Story, Task, Bug, Sub-task';

test('9-R2: a new workspace has the six built-in types, in level order', function () {
    expect(app(IssueTypeService::class)->options($this->ws))->toBe([
        ['name' => 'Initiative', 'key' => 'initiative', 'level' => 2, 'icon' => 'Flag', 'color' => 'sand'],
        ['name' => 'Epic', 'key' => 'epic', 'level' => 1, 'icon' => 'Zap', 'color' => 'amber'],
        ['name' => 'Story', 'key' => 'story', 'level' => 0, 'icon' => 'Bookmark', 'color' => 'cobalt'],
        ['name' => 'Task', 'key' => 'task', 'level' => 0, 'icon' => 'SquareCheck', 'color' => 'slate'],
        ['name' => 'Bug', 'key' => 'bug', 'level' => 0, 'icon' => 'Bug', 'color' => 'coral'],
        ['name' => 'Sub-task', 'key' => 'subtask', 'level' => -1, 'icon' => 'CornerDownRight', 'color' => 'sky'],
    ]);
    // Seeding again adds nothing.
    app(IssueTypeService::class)->seed($this->ws);
    expect($this->ws->issueTypes()->count())->toBe(6);
});

test('9-R2: sign-up makes a workspace with the six types', function () {
    config(['pm.edition' => 'cloud']);
    $this->post('/register', ['name' => 'New Person', 'email' => 'new@example.com', 'password' => 'password', 'password_confirmation' => 'password', 'workspace_name' => 'New Co']);

    $workspace = User::where('email', 'new@example.com')->sole()->workspaces()->sole();
    expect($workspace->issueTypes()->orderByDesc('level')->orderBy('id')->pluck('name')->implode(', '))->toBe(BUILT_IN_NAMES);
});

test('9-R3: type takes a name or a built-in key in any case; output type is the name', function () {
    apiAs($this->ann);

    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'a', 'type' => 'bug'])->assertCreated()->assertJsonPath('data.type', 'Bug');
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'b', 'type' => 'STORY'])->assertCreated()->assertJsonPath('data.type', 'Story');
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'c', 'type' => 'Initiative'])->assertCreated()->assertJsonPath('data.type', 'Initiative');
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'd', 'type' => 'sub-task', 'parent' => 'WEB-1'])->assertCreated()->assertJsonPath('data.type', 'Sub-task');
    $this->patchJson('/api/v1/issues/WEB-1', ['type' => 'task', 'version' => 1])->assertOk()->assertJsonPath('data.type', 'Task');

    expect(mcpJson(makeAgent($this->ann)[1], 'get_issue', ['issue' => 'WEB-2'])['type'])->toBe('Story');
});

test('9-R3: an unknown type, or one of another workspace, is refused listing this workspace\'s types', function () {
    $other = makeWorkspace(User::factory()->create(), 'other');
    IssueType::create(['workspace_id' => $other->id, 'name' => 'Spike', 'level' => 0, 'icon' => 'FlaskConical', 'color' => 'teal']);
    useWorkspace($this->ws, $this->ann);
    apiAs($this->ann);

    foreach (['Feature', 'Spike'] as $name) {
        $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => $name])->assertUnprocessable()
            ->assertJsonPath('errors.type.0', "Unknown type \"{$name}\". Types in this workspace: ".BUILT_IN_NAMES.'.');
    }
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => str_repeat('a', 41)])->assertUnprocessable()->assertJsonValidationErrors('type');
    expect($this->web->issues()->count())->toBe(0);
});

test('9-R3: without a type, create picks Task, or the level below the parent', function () {
    $story = makeIssue($this->web, $this->ann, ['type' => 'story']);
    $epic = makeIssue($this->web, $this->ann, ['type' => 'epic']);

    expect(makeIssue($this->web, $this->ann)->issueType->name)->toBe('Task')
        ->and(makeIssue($this->web, $this->ann, ['parent' => $story->key])->issueType->name)->toBe('Sub-task')
        ->and(makeIssue($this->web, $this->ann, ['epic' => $epic->key])->issueType->name)->toBe('Task')
        ->and(app(IssueTypeService::class)->defaultFor($this->ws, 1)->name)->toBe('Task')
        ->and(app(IssueTypeService::class)->defaultFor($this->ws, 2)->name)->toBe('Epic');
});

test('Task 1 level rule: an epic link needs a level 1 target and a level 0 issue; a parent needs level 0 over level -1', function () {
    apiAs($this->ann);
    makeIssue($this->web, $this->ann, ['type' => 'epic']);
    makeIssue($this->web, $this->ann, ['type' => 'story']);
    $fail = fn (array $data, string $field, string $message) => $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', ...$data])
        ->assertUnprocessable()->assertJsonPath("errors.{$field}.0", $message);

    $fail(['epic' => 'WEB-2'], 'epic', 'WEB-2 is a Story, not an epic. Use the parent field to make a sub-task.');
    $fail(['type' => 'epic', 'epic' => 'WEB-1'], 'epic', 'Epics cannot belong to an epic.');
    $fail(['type' => 'task', 'parent' => 'WEB-2'], 'parent', 'Tasks cannot be sub-tasks. Use the type Sub-task.');
    $fail(['type' => 'subtask', 'parent' => 'WEB-1'], 'parent', 'WEB-1 is an Epic. Use the epic field to link to an epic.');

    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'sub', 'parent' => 'WEB-2'])->assertCreated();
    $fail(['parent' => 'WEB-3'], 'parent', 'WEB-3 is already a sub-task; sub-tasks are only one level deep.');
    $this->patchJson('/api/v1/issues/WEB-2', ['type' => 'epic', 'version' => 1])->assertUnprocessable()
        ->assertJsonPath('errors.type.0', 'WEB-2 has sub-tasks, so it cannot become an Epic.');
});

test('9-R6 (PR 89 review): a Sub-task needs a parent on create, on clearing the parent and on a retype', function () {
    apiAs($this->ann);
    $story = makeIssue($this->web, $this->ann, ['type' => 'story']);
    $sub = makeIssue($this->web, $this->ann, ['parent' => $story->key]);
    $task = makeIssue($this->web, $this->ann);
    $message = 'Sub-tasks need a parent. Send parent, or pick another type.';

    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'subtask'])->assertUnprocessable()->assertJsonPath('errors.parent.0', $message);
    $this->patchJson("/api/v1/issues/{$sub->key}", ['parent' => null, 'version' => 1])->assertUnprocessable()->assertJsonPath('errors.parent.0', $message);
    $this->patchJson("/api/v1/issues/{$task->key}", ['type' => 'subtask', 'version' => 1])->assertUnprocessable()->assertJsonPath('errors.parent.0', $message);
    expect($sub->fresh()->parent_id)->toBe($story->id);

    // Clearing the parent together with a type that stands alone is fine.
    $this->patchJson("/api/v1/issues/{$sub->key}", ['parent' => null, 'type' => 'task', 'version' => 1])->assertOk();
    expect($sub->fresh())->parent_id->toBeNull()->issueType->name->toBe('Task');
});

test('9-R13: the type filter takes names or keys in any case', function () {
    apiAs($this->ann);
    makeIssue($this->web, $this->ann, ['type' => 'bug']);
    makeIssue($this->web, $this->ann);
    $keys = fn (string $query) => collect($this->getJson("/api/v1/projects/WEB/issues?{$query}")->assertOk()->json('data'))->pluck('key')->all();

    expect($keys('type=bug'))->toBe(['WEB-1'])
        ->and($keys('type=Bug'))->toBe(['WEB-1'])
        ->and($keys('type[]=Task&type[]=bug&sort=key'))->toBe(['WEB-1', 'WEB-2'])
        // 4-R4: an unknown name is kept and matches nothing.
        ->and($keys('type=saga'))->toBe([]);
});

test('9-R13: sort by type puts higher levels first', function () {
    apiAs($this->ann);
    makeIssue($this->web, $this->ann, ['type' => 'task']);
    makeIssue($this->web, $this->ann, ['type' => 'epic']);
    makeIssue($this->web, $this->ann, ['type' => 'bug']);

    expect(collect($this->getJson('/api/v1/projects/WEB/issues?sort=type')->json('data'))->pluck('type')->all())->toBe(['Epic', 'Bug', 'Task']);
});

test('9-D1: board and backlog show levels 0 and -1 and hide epics and initiatives', function () {
    apiAs($this->ann);
    makeIssue($this->web, $this->ann, ['type' => 'initiative']);
    makeIssue($this->web, $this->ann, ['type' => 'epic']);
    $story = makeIssue($this->web, $this->ann, ['type' => 'story']);
    makeIssue($this->web, $this->ann, ['parent' => $story->key]);

    $board = collect($this->getJson('/api/v1/projects/WEB/board')->assertOk()->json('data.columns'))->flatMap(fn ($c) => collect($c['issues'])->pluck('key'))->all();
    $backlog = collect($this->getJson('/api/v1/projects/WEB/backlog')->assertOk()->json('data.backlog.issues'))->pluck('key')->all();

    expect($board)->toBe(['WEB-3', 'WEB-4'])->and($backlog)->toBe(['WEB-3', 'WEB-4']);
});

test('9-R14: release notes group by the built-in key, so a renamed Story is still a feature', function () {
    app(VersionService::class)->create($this->web, $this->ann, ['name' => '1.0']);
    makeIssue($this->web, $this->ann, ['title' => 'Checkout', 'type' => 'story', 'status' => 'Done', 'fix_versions' => ['1.0']]);
    makeIssue($this->web, $this->ann, ['title' => 'Crash', 'type' => 'bug', 'status' => 'Done', 'fix_versions' => ['1.0']]);
    $this->ws->issueTypes()->where('key', 'story')->update(['name' => 'Feature']);
    apiAs($this->ann);

    $data = $this->getJson('/api/v1/projects/WEB/versions/1.0/release-notes-sources')->assertOk()->json('data');

    expect(collect($data['features'])->map(fn ($i) => [$i['title'], $i['type']])->all())->toBe([['Checkout', 'Feature']])
        ->and(collect($data['fixes'])->pluck('title')->all())->toBe(['Crash']);
});

test('the shared Inertia prop carries the workspace\'s types', function () {
    $this->actingAs($this->ann)->get(w('/projects/WEB'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('issue_types.0.name', 'Initiative')->where('issue_types.5', ['name' => 'Sub-task', 'key' => 'subtask', 'level' => -1, 'icon' => 'CornerDownRight', 'color' => 'sky']));
});

test('clone keeps the type and its sub-tasks stay Sub-tasks', function () {
    $story = makeIssue($this->web, $this->ann, ['type' => 'story']);
    makeIssue($this->web, $this->ann, ['parent' => $story->key]);

    $clone = app(IssueService::class)->clone($story->fresh(), $this->ann, subtasks: true);

    expect($clone->issueType->name)->toBe('Story')
        ->and($this->web->issues()->where('parent_id', $clone->id)->sole()->issueType->name)->toBe('Sub-task');
});

test('9-R14: a sub-task cloned alone stays a Sub-task under the same parent', function () {
    $story = makeIssue($this->web, $this->ann, ['type' => 'story']);
    $sub = makeIssue($this->web, $this->ann, ['parent' => $story->key]);

    $clone = app(IssueService::class)->clone($sub->fresh(), $this->ann);

    expect($clone->issueType->name)->toBe('Sub-task')->and($clone->parent_id)->toBe($story->id);
});
