<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\User;
use App\Services\FilterService;
use App\Services\IssueTypeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/* Step 9 PR 1 review: attacks on type input and the type filter across workspaces, and on who may send a type. A failing test is a finding. */

const ATTACK_TYPES = 'Initiative, Epic, Story, Task, Bug, Sub-task';

beforeEach(function () {
    Queue::fake();
    // The other workspace first, so its type rows have the lower ids (an unscoped lookup would pick them).
    $this->zed = User::factory()->create(['email' => 'zed@example.com']);
    $this->other = makeWorkspace($this->zed, 'other');
    $this->ops = makeProject($this->zed, 'OPS');
    $this->spike = IssueType::create(['workspace_id' => $this->other->id, 'name' => 'Spike', 'level' => 0, 'icon' => 'FlaskConical', 'color' => 'teal']);
    // A renamed built-in there: its name exists nowhere in acme.
    $this->other->issueTypes()->where('key', 'task')->update(['name' => 'Ops Chore']);
    $this->secret = makeIssue($this->ops, $this->zed, ['title' => 'OPS-SECRET spike', 'type' => 'Spike']);
    makeIssue($this->ops, $this->zed, ['title' => 'OPS-SECRET bug', 'type' => 'bug']);

    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->task = makeIssue($this->web, $this->ann, ['title' => 'Mine']);
    $this->viewer = addMember($this->web, User::factory()->create(['email' => 'vic@example.com']), ProjectRole::Viewer);
});

/** Every foreign type reference an attacker might try: a custom name, a renamed built-in's name, raw ids. */
function foreignTypeRefs(): array
{
    $other = test()->other;

    return ['Spike', 'spike', 'Ops Chore', (string) test()->spike->id, (string) $other->issueTypes()->where('key', 'bug')->value('id')];
}

function webState(): array
{
    return Issue::withTrashed()->where('project_id', test()->web->id)->orderBy('id')->get(['id', 'title', 'issue_type_id', 'version', 'parent_id'])->toArray();
}

test('REST create and update refuse another workspace\'s type (name, renamed name or id), listing only this workspace\'s types', function () {
    apiAs($this->ann);
    $before = webState();

    foreach (foreignTypeRefs() as $ref) {
        $msg = "Unknown type \"{$ref}\". Types in this workspace: ".ATTACK_TYPES.'.';
        $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => $ref])->assertUnprocessable()->assertJsonPath('errors.type.0', $msg);
        $this->patchJson('/api/v1/issues/WEB-1', ['type' => $ref, 'version' => 1])->assertUnprocessable()->assertJsonPath('errors.type.0', $msg);
    }
    expect(webState())->toEqual($before);
});

test('a built-in key resolves to this workspace\'s row, never the other workspace\'s (lower id) row', function () {
    apiAs($this->ann);
    foreach (['bug', 'BUG', 'subtask', 'Sub-task', 'epic', 'initiative', 'story'] as $i => $ref) {
        $data = ['title' => "k{$i}", 'type' => $ref, ...(in_array($ref, ['subtask', 'Sub-task'], true) ? ['parent' => 'WEB-1'] : [])];
        $key = $this->postJson('/api/v1/projects/WEB/issues', $data)->assertCreated()->json('data.key');
        $issue = Issue::where('project_id', $this->web->id)->where('number', (int) explode('-', $key)[1])->sole();
        expect(IssueType::find($issue->issue_type_id)->workspace_id)->toBe($this->ws->id);
    }
});

test('REST bulk create and bulk update refuse another workspace\'s type and save nothing (all or nothing)', function () {
    apiAs($this->ann);
    $before = webState();

    $this->postJson('/api/v1/projects/WEB/issues/bulk', ['issues' => [['title' => 'ok', 'type' => 'bug'], ['title' => 'bad', 'type' => 'Spike']]])
        ->assertUnprocessable();
    $this->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-1', 'version' => 1, 'type' => 'Ops Chore']]])->assertUnprocessable();

    expect(webState())->toEqual($before);
});

test('MCP create_issue, update_issue and bulk_create_issues refuse another workspace\'s type and save nothing', function () {
    [, $token] = makeAgent($this->ann);
    $before = webState();
    $mcp = fn (string $tool, array $args) => asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]])
        ->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');

    expect($mcp('create_issue', ['project' => 'WEB', 'title' => 'x', 'type' => 'Spike']))->toContain('Unknown type "Spike". Types in this workspace: '.ATTACK_TYPES)
        ->and($mcp('update_issue', ['issue' => 'WEB-1', 'type' => 'Ops Chore', 'version' => 1]))->toContain('Unknown type "Ops Chore"')
        ->and($mcp('bulk_create_issues', ['project' => 'WEB', 'issues' => [['title' => 'a'], ['title' => 'b', 'type' => 'spike']]]))->toContain('Unknown type');
    expect(webState())->toEqual($before);
});

test('CSV import refuses another workspace\'s type on a row and imports nothing', function () {
    $csv = "Title,Type\nGood,bug\nBad,Spike\n";
    $this->actingAs($this->ann)->from(w('/projects/WEB/import'))
        ->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)])->assertSessionHasNoErrors();
    $pending = Cache::get("pm:import:{$this->ws->id}:{$this->ann->id}:{$this->web->id}");
    $before = webState();

    $this->actingAs($this->ann)->from(w('/projects/WEB/import'))
        ->post(w('/projects/WEB/import'), ['mapping' => ['title' => 0, 'type' => 1], 'upload' => $pending['id']]);

    expect(webState())->toEqual($before)
        ->and(Issue::where('project_id', $this->web->id)->whereIn('title', ['Good', 'Bad'])->exists())->toBeFalse();
});

test('the type filter never reaches another workspace\'s issues, by its custom name, its renamed name or a shared key', function () {
    apiAs($this->ann);
    $titles = fn (string $query) => collect($this->getJson("/api/v1/issues?{$query}")->assertOk()->json('data'))->pluck('title')->all();

    expect($titles('type=Spike'))->toBe([])
        ->and($titles('type=Ops%20Chore'))->toBe([])
        ->and($titles('type=bug'))->toBe([])
        ->and($titles('type=task'))->toBe(['Mine']);
    // The board's filter too, and its options list this workspace's types only.
    $this->getJson('/api/v1/projects/WEB/board?type=Spike')->assertOk()->assertDontSee('OPS-SECRET');
    expect(app(FilterService::class)->options($this->ann, $this->web)['types'])->toBe(explode(', ', ATTACK_TYPES))
        ->and(app(FilterService::class)->options($this->ann)['types'])->toBe(explode(', ', ATTACK_TYPES));
});

test('the shared issue_types prop, project issue options and the RunPrompt type list hold this workspace\'s types only', function () {
    $this->actingAs($this->ann)->get(w('/projects/WEB'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('issue_types', app(IssueTypeService::class)->options($this->ws))
            ->where('issue_types', fn ($types) => ! collect($types)->pluck('name')->intersect(['Spike', 'Ops Chore'])->count()));
    expect(json_encode(app(IssueTypeService::class)->options($this->ws)))->not->toContain('Spike')->not->toContain('Ops Chore');
});

test('a Viewer (web) and a read-only token cannot change a type, and a Viewer cannot create with one', function () {
    $before = webState();

    $this->actingAs($this->viewer)->patch(w('/issues/WEB-1'), ['type' => 'bug', 'version' => 1])->assertForbidden();
    $this->actingAs($this->viewer)->post(w('/projects/WEB/issues'), ['title' => 'v', 'type' => 'bug'])->assertForbidden();

    [, $token] = makeAgent($this->ann, AgentLevel::Read);
    asToken($token)->patchJson('/api/v1/issues/WEB-1', ['type' => 'bug', 'version' => 1])->assertForbidden();
    asToken($token)->postJson('/api/v1/projects/WEB/issues', ['title' => 'r', 'type' => 'bug'])->assertForbidden();
    asToken($token)->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-1', 'version' => 1, 'type' => 'bug']]])->assertForbidden();

    expect(webState())->toEqual($before);
});

test('Task 1 level rule holds on every input path: a sub-task under a sub-task, an epic under an epic, nothing saved', function () {
    apiAs($this->ann);
    $story = makeIssue($this->web, $this->ann, ['type' => 'story']);
    $sub = makeIssue($this->web, $this->ann, ['parent' => $story->key]);
    $epic = makeIssue($this->web, $this->ann, ['type' => 'epic']);
    $before = webState();

    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'subtask', 'parent' => $sub->key])->assertUnprocessable()->assertJsonValidationErrors('parent');
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'initiative', 'epic' => $epic->key])->assertUnprocessable()->assertJsonValidationErrors('epic');
    // Re-typing a sub-task to a level 0 type while it keeps its parent.
    $this->patchJson("/api/v1/issues/{$sub->key}", ['type' => 'bug', 'version' => $sub->version])->assertUnprocessable()->assertJsonValidationErrors('parent');
    // A story with sub-tasks can't become an Initiative either.
    $this->patchJson("/api/v1/issues/{$story->key}", ['type' => 'Initiative', 'version' => $story->fresh()->version])->assertUnprocessable()->assertJsonValidationErrors('type');
    // Bulk: one bad item, nothing saved.
    $this->postJson('/api/v1/projects/WEB/issues/bulk', ['issues' => [['title' => 'fine'], ['title' => 'deep', 'type' => 'subtask', 'parent' => $sub->key]]])->assertUnprocessable();
    // A parent key from another workspace is just not found.
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'subtask', 'parent' => $this->secret->key])->assertUnprocessable()->assertJsonValidationErrors('parent');

    expect(webState())->toEqual($before);
});

test('a sub-task cloned alone never becomes a parentless Sub-task (9-R14: it stays under the same parent)', function () {
    apiAs($this->ann);
    $story = makeIssue($this->web, $this->ann, ['type' => 'story']);
    $sub = makeIssue($this->web, $this->ann, ['parent' => $story->key]);

    $key = $this->postJson("/api/v1/issues/{$sub->key}/clone", [])->assertCreated()->json('data.key');
    $clone = Issue::where('project_id', $this->web->id)->where('number', (int) explode('-', $key)[1])->sole();

    expect($clone->issueType->level >= 0 || $clone->parent_id === $story->id)->toBeTrue();
});
