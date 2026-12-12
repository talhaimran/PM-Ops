<?php

use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\User;
use App\Services\WebhookPayload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/* Step 9 PR 2: attacks on the one parent field: parents out of reach, and parents or children leaking through output. A failing test is a finding. */

beforeEach(function () {
    Queue::fake();
    // Another workspace with a project keyed like ours and an Initiative at WEB-1 there too.
    $this->zed = User::factory()->create();
    makeWorkspace($this->zed, 'other');
    $this->foreign = makeProject($this->zed, 'SEC');
    makeIssue($this->foreign, $this->zed, ['title' => 'Foreign initiative', 'type' => 'initiative']);

    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->opsInitiative = makeIssue($this->ops, $this->ann, ['title' => 'OPS-SECRET initiative', 'type' => 'initiative']);
    $this->webEpic = makeIssue($this->web, $this->ann, ['title' => 'Web epic', 'parent' => 'OPS-1']);
    $this->task = makeIssue($this->web, $this->ann, ['title' => 'Task']);
    // Bob sees WEB only.
    $this->bob = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    joinWorkspace($this->bob);
});

function hierarchyState(): array
{
    return Issue::withTrashed()->orderBy('id')->get(['id', 'title', 'issue_type_id', 'parent_id', 'version'])->toArray();
}

test('a parent in another workspace is not found, on create, update, bulk and MCP; nothing saved', function () {
    apiAs($this->ann);
    $before = hierarchyState();
    $message = 'Issue "SEC-1" was not found.';

    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'epic', 'parent' => 'SEC-1'])->assertUnprocessable()->assertJsonPath('errors.parent.0', $message);
    $this->patchJson('/api/v1/issues/WEB-1', ['parent' => 'SEC-1', 'version' => 1])->assertUnprocessable()->assertJsonPath('errors.parent.0', $message);
    $this->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-1', 'version' => 1, 'parent' => 'SEC-1']]])->assertUnprocessable();
    [, $token] = makeAgent($this->ann);
    expect(asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'update_issue', 'arguments' => ['issue' => 'WEB-1', 'parent' => 'SEC-1', 'version' => 1]]])
        ->json('result.content.0.text'))->toContain($message);

    expect(hierarchyState())->toEqual($before);
});

test('a parent in a project the writer can\'t see reads exactly like an unknown key (person, scoped agent, epic alias, CSV)', function () {
    $before = hierarchyState();
    apiAs($this->bob);
    foreach (['OPS-1', 'OPS-404'] as $key) {
        $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'epic', 'parent' => $key])->assertUnprocessable()
            ->assertExactJson(['message' => "Issue \"{$key}\" was not found.", 'errors' => ['parent' => ["Issue \"{$key}\" was not found."]]]);
    }
    $this->patchJson('/api/v1/issues/WEB-2', ['epic' => 'OPS-1', 'version' => 1])->assertUnprocessable()->assertJsonPath('errors.epic.0', 'Issue "OPS-1" was not found.');

    // Ann can see OPS, her agent limited to WEB can't.
    apiAs($this->ann, projects: ['WEB']);
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'epic', 'parent' => 'OPS-1'])->assertUnprocessable()->assertJsonPath('errors.parent.0', 'Issue "OPS-1" was not found.');

    $this->actingAs($this->bob)->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('i.csv', "Title,Type,Parent\nX,epic,OPS-1\n")]);
    $id = Cache::get("pm:import:{$this->ws->id}:{$this->bob->id}:{$this->web->id}")['id'] ?? null;
    $this->actingAs($this->bob)->post(w('/projects/WEB/import/preview'), ['mapping' => ['title' => 0, 'type' => 1, 'parent' => 2], 'upload' => $id]);
    expect(session('import_preview')['errors'] ?? null)->toBe([['row' => 2, 'message' => 'Issue "OPS-1" was not found.']]);

    expect(hierarchyState())->toEqual($before);
});

test('a WEB issue whose parent is in a hidden project shows no parent and no epic, on the issue, the list and the board', function () {
    apiAs($this->bob);

    $this->getJson('/api/v1/issues/WEB-1')->assertOk()->assertJsonPath('data.parent', null)->assertJsonPath('data.epic', null)->assertDontSee('OPS-');
    $this->getJson('/api/v1/projects/WEB/issues')->assertOk()->assertDontSee('OPS-');
    $this->getJson('/api/v1/issues?q=Web')->assertOk()->assertDontSee('OPS-');

    // Ann sees it, with its own project's key.
    apiAs($this->ann);
    $this->getJson('/api/v1/issues/WEB-1')->assertOk()->assertJsonPath('data.parent.key', 'OPS-1');
});

test('an Initiative\'s children in a project the reader can\'t see are never listed', function () {
    $carol = addMember($this->ops, User::factory()->create(), ProjectRole::Member);
    joinWorkspace($carol);
    makeIssue($this->ops, $this->ann, ['title' => 'Ops epic', 'parent' => 'OPS-1']);
    apiAs($carol);

    $this->getJson('/api/v1/issues/OPS-1')->assertOk()->assertJsonPath('data.subtasks', [['key' => 'OPS-2', 'title' => 'Ops epic', 'type' => 'Epic', 'status' => 'To Do', 'category' => 'to_do', 'status_color' => null]])
        ->assertDontSee('Web epic');
});

test('a webhook payload names a parent in another project only as hidden', function () {
    $payload = WebhookPayload::build($this->web, 'issue.updated', ['issue' => $this->webEpic], $this->ann);

    expect($payload['issue']['parent'])->toBe(WebhookPayload::HIDDEN)->and($payload['issue']['epic'])->toBeNull()
        ->and(json_encode($payload))->not->toContain('OPS-');
});

test('a retype refused for children in a project the writer can\'t see neither names nor counts them', function () {
    $webInitiative = makeIssue($this->web, $this->ann, ['title' => 'Web initiative', 'type' => 'initiative']);
    makeIssue($this->ops, $this->ann, ['title' => 'OPS-SECRET epic', 'parent' => $webInitiative->key]);
    apiAs($this->bob);
    $before = hierarchyState();

    $this->patchJson("/api/v1/issues/{$webInitiative->key}", ['type' => 'epic', 'version' => 1])->assertUnprocessable()
        ->assertExactJson(['message' => 'WEB-3 must stay at level 2, so its child issues stay one level below it.', 'errors' => ['type' => ['WEB-3 must stay at level 2, so its child issues stay one level below it.']]]);
    expect(hierarchyState())->toEqual($before);
});
