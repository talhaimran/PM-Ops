<?php

use App\Enums\AgentLevel;
use App\Models\IssueScopeEvent;
use App\Models\User;
use App\Services\AgentRunService;
use App\Services\Ai\AiReply;
use App\Services\ChangeSetService;
use App\Services\CurrentWorkspace;
use App\Services\IssueService;
use App\Services\VersionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

// 10-R19: issue_scope_events, written only by HistoryRecorder::scopeChanged from IssueService (fix versions and parent).

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->web = makeProject($this->ann, 'WEB');
    $svc = app(VersionService::class);
    [$this->a, $this->b, $this->c] = [$svc->create($this->web, $this->ann, ['name' => 'A']), $svc->create($this->web, $this->ann, ['name' => 'B']), $svc->create($this->web, $this->ann, ['name' => 'C'])];
    $this->epic = makeIssue($this->web, $this->ann, ['title' => 'Epic', 'type' => 'epic']);
    $this->epic2 = makeIssue($this->web, $this->ann, ['title' => 'Epic 2', 'type' => 'epic']);
    $this->issues = app(IssueService::class);
    // [scope, scope_id, event] per row, in write order.
    $this->events = fn (?int $issue = null) => IssueScopeEvent::when($issue, fn ($q) => $q->where('issue_id', $issue))->orderBy('id')->get()
        ->map(fn ($e) => [$e->scope, $e->scope_id, $e->event])->all();
});

test('create with fix versions and a parent writes joined rows, attributed like history; affects versions write none', function () {
    $issue = makeIssue($this->web, $this->ann, ['fix_versions' => ['A', 'B'], 'affects_versions' => ['C'], 'parent' => $this->epic->key]);

    expect(($this->events)($issue->id))->toEqualCanonicalizing([['version', $this->a->id, 'joined'], ['version', $this->b->id, 'joined'], ['parent', $this->epic->id, 'joined']]);
    $row = IssueScopeEvent::where('issue_id', $issue->id)->first();
    expect($row->only(['user_id', 'agent_id', 'via']))->toEqual(['user_id' => $this->ann->id, 'agent_id' => null, 'via' => 'web'])
        ->and($row->created_at)->not->toBeNull();
    // The epics themselves have no parent and no version: nothing.
    expect(($this->events)($this->epic->id))->toBe([]);
});

test('update fix_versions [A,B] to [B,C] writes A left and C joined, nothing for B; affects_versions writes nothing', function () {
    $issue = makeIssue($this->web, $this->ann, ['fix_versions' => ['A', 'B']]);
    IssueScopeEvent::query()->delete();

    $this->issues->update($issue, $this->ann, ['fix_versions' => ['B', 'C']]);
    $this->issues->update($issue->refresh(), $this->ann, ['affects_versions' => ['A']]);
    // Same list again: no change, no row.
    $this->issues->update($issue->refresh(), $this->ann, ['fix_versions' => ['C', 'B']]);

    expect(($this->events)())->toEqualCanonicalizing([['version', $this->a->id, 'left'], ['version', $this->c->id, 'joined']]);
});

test('re-parent writes old left and new joined; clearing the parent writes left', function () {
    $issue = makeIssue($this->web, $this->ann, ['parent' => $this->epic->key]);
    IssueScopeEvent::query()->delete();

    $this->issues->update($issue, $this->ann, ['parent' => $this->epic2->key]);
    expect(($this->events)())->toEqualCanonicalizing([['parent', $this->epic->id, 'left'], ['parent', $this->epic2->id, 'joined']]);

    $this->issues->update($issue->refresh(), $this->ann, ['parent' => null]);
    expect(array_slice(($this->events)(), 2))->toBe([['parent', $this->epic2->id, 'left']]);
});

test('a rolled-back update writes no row', function () {
    $issue = makeIssue($this->web, $this->ann);
    IssueScopeEvent::query()->delete();

    try {
        DB::transaction(function () use ($issue) {
            $this->issues->update($issue, $this->ann, ['fix_versions' => ['A'], 'parent' => $this->epic->key]);
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }

    expect(IssueScopeEvent::count())->toBe(0);
});

test('REST and MCP writes say via api and mcp, with the agent', function () {
    $issue = makeIssue($this->web, $this->ann);
    [$agent, $token] = makeAgent($this->ann, AgentLevel::Write);
    IssueScopeEvent::query()->delete();

    asToken($token)->patchJson('/api/v1/issues/'.$issue->key, ['fix_versions' => ['A'], 'version' => $issue->version])->assertOk();
    mcpJson($token, 'update_issue', ['issue' => $issue->key, 'parent' => $this->epic->key, 'version' => $issue->refresh()->version]);

    expect(IssueScopeEvent::orderBy('id')->get()->map->only(['scope', 'event', 'agent_id', 'via'])->all())->toEqual([
        ['scope' => 'version', 'event' => 'joined', 'agent_id' => $agent->id, 'via' => 'api'],
        ['scope' => 'parent', 'event' => 'joined', 'agent_id' => $agent->id, 'via' => 'mcp'],
    ]);
});

test('bulk add and remove, CSV import and clone each write rows', function () {
    makeIssue($this->web, $this->ann, ['fix_versions' => ['A']]);
    $two = makeIssue($this->web, $this->ann);
    IssueScopeEvent::query()->delete();

    foreach (['fix_versions_add' => ['B'], 'fix_versions_remove' => ['A']] as $field => $names) {
        $this->flushSession();
        $this->actingAs($this->ann)->from(w('/search'))->post(w('/bulk-edit/preview'), ['keys' => ['WEB-3', $two->key], 'changes' => [$field => $names]]);
        $this->actingAs($this->ann)->from(w('/search'))->post(w('/bulk-edit/apply'), ['items' => session('bulk')['preview']['items'], 'changes' => [$field => $names]])->assertSessionHasNoErrors();
    }
    expect(($this->events)())->toEqualCanonicalizing([['version', $this->b->id, 'joined'], ['version', $this->b->id, 'joined'], ['version', $this->a->id, 'left']]);

    IssueScopeEvent::query()->delete();
    $csv = "Title,Fix versions,Parent\nImported,C,{$this->epic->key}\n";
    $this->actingAs($this->ann)->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)]);
    $this->actingAs($this->ann)->post(w('/projects/WEB/import/preview'), ['mapping' => ['title' => 0, 'fix_versions' => 1, 'parent' => 2]]);
    $this->actingAs($this->ann)->post(w('/projects/WEB/import'), ['mapping' => ['title' => 0, 'fix_versions' => 1, 'parent' => 2], 'upload' => session('import_preview')['upload']])->assertSessionHasNoErrors();
    expect(($this->events)())->toEqualCanonicalizing([['version', $this->c->id, 'joined'], ['parent', $this->epic->id, 'joined']]);

    IssueScopeEvent::query()->delete();
    $parent = makeIssue($this->web, $this->ann, ['fix_versions' => ['A']]);
    $sub = makeIssue($this->web, $this->ann, ['type' => 'sub-task', 'parent' => $parent->key]);
    IssueScopeEvent::query()->delete();
    $clone = $this->issues->clone($parent, $this->ann, subtasks: true);
    $subClone = $clone->children()->sole();
    expect(($this->events)($clone->id))->toBe([['version', $this->a->id, 'joined']])
        ->and(($this->events)($subClone->id))->toBe([['parent', $clone->id, 'joined']])
        ->and(($this->events)($sub->id))->toBe([]);
});

test('a release moving open issues writes left on the released version and joined on the target', function () {
    $open = makeIssue($this->web, $this->ann, ['fix_versions' => ['A']]);
    makeIssue($this->web, $this->ann, ['fix_versions' => ['A'], 'status' => 'Done']);
    IssueScopeEvent::query()->delete();

    app(VersionService::class)->release($this->a, $this->ann, ['move_open_issues_to' => 'B', 'confirm' => true]);

    expect(($this->events)())->toEqualCanonicalizing([['version', $this->a->id, 'left'], ['version', $this->b->id, 'joined']])
        ->and(IssueScopeEvent::pluck('issue_id')->unique()->all())->toBe([$open->id]);
});

test('a change-set apply writes rows as the starter, naming the agent, via web', function () {
    [$agent] = makeAgent($this->ann, AgentLevel::Write, name: 'Helper');
    aiReady(app(CurrentWorkspace::class)->get());
    $issue = makeIssue($this->web, $this->ann, ['title' => 'Login fails']);
    scriptAi([toolReply('propose_child_issue', ['title' => 'Add a login test']), new AiReply('Done.', [], 10, 5)]);
    $run = runAgentNow(app(AgentRunService::class)->start($this->ann, $agent, $issue, null, 'Split it.'));
    IssueScopeEvent::query()->delete();

    app(ChangeSetService::class)->apply($run, $this->ann);

    expect(IssueScopeEvent::sole()->only(['scope', 'scope_id', 'event', 'user_id', 'agent_id', 'via']))
        ->toEqual(['scope' => 'parent', 'scope_id' => $issue->id, 'event' => 'joined', 'user_id' => $this->ann->id, 'agent_id' => $agent->id, 'via' => 'web']);
});

test('delete and restore write nothing', function () {
    $issue = makeIssue($this->web, $this->ann, ['fix_versions' => ['A'], 'parent' => $this->epic->key]);
    IssueScopeEvent::query()->delete();

    $this->issues->delete($issue, $this->ann);
    $this->issues->restore($issue->refresh(), $this->ann);

    expect(IssueScopeEvent::count())->toBe(0);
});
