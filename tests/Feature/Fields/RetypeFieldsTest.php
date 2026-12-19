<?php

use App\Http\Resources\IssueResource;
use App\Models\Activity;
use App\Models\Issue;
use App\Models\IssueFieldValue;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use Illuminate\Validation\ValidationException;

// Step 11 PR 2 (11-R12): a retype drops the values of fields the new type lacks (live, archived and hidden ones) only after
// a confirm; the activity row logs each one, and the web Undo brings type and values back.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    $types = app(IssueTypeService::class);
    // Bug: Severity, Environment, Customer; Task shares Customer.
    $types->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, [['field' => 'severity'], ['field' => 'environment'], ['field' => 'customer']]);
    $types->setFields($this->ws->issueTypes()->where('key', 'task')->sole(), $this->ann, [['field' => 'customer']]);
    $this->issues = app(IssueService::class);
    $this->bug = makeIssue($this->web, $this->ann, ['title' => 'Crash', 'type' => 'bug', 'custom_fields' => ['severity' => 'S1', 'environment' => 'Production', 'customer' => 'Acme']]);
    $this->question = 'Changing WEB-1 to Task removes Severity (S1) and Environment (Production).';
    $this->out = fn () => json_decode(json_encode((new IssueResource(Issue::sole()))->resolve()['custom_fields']), true);
});

test('without confirm nothing is saved; with it the values go and each is logged as a change to null', function () {
    expect(fn () => $this->issues->update($this->bug->fresh(), $this->ann, ['type' => 'task']))
        ->toThrow(ValidationException::class, $this->question)
        ->and(Issue::sole()->issueType->name)->toBe('Bug')->and(IssueFieldValue::count())->toBe(3);

    $issue = $this->issues->update($this->bug->fresh(), $this->ann, ['type' => 'task', 'confirm' => true]);
    expect($issue->issueType->name)->toBe('Task')->and(($this->out)())->toBe(['customer' => 'Acme'])
        ->and(IssueFieldValue::count())->toBe(1)
        ->and(Activity::latest('id')->first()->changes)->toEqual([
            'type' => ['from' => 'Bug', 'to' => 'Task'], 'field:severity' => ['from' => 'S1', 'to' => null], 'field:environment' => ['from' => 'Production', 'to' => null],
        ]);
});

test('archived and hidden values are dropped too, and named', function () {
    app(CustomFieldService::class)->archive(field($this->ws, 'environment'), $this->ann);
    // Severity leaves Bug: its value is hidden, still on the issue.
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, [['field' => 'customer']]);

    expect(fn () => $this->issues->update($this->bug->fresh(), $this->ann, ['type' => 'task']))->toThrow(ValidationException::class, $this->question);
    $this->issues->update($this->bug->fresh(), $this->ann, ['type' => 'task', 'confirm' => true]);
    expect(IssueFieldValue::count())->toBe(1);
});

test('a retype that drops nothing asks nothing', function () {
    $task = makeIssue($this->web, $this->ann, ['title' => 'T', 'custom_fields' => ['customer' => 'Acme']]);

    expect($this->issues->update($task, $this->ann, ['type' => 'bug'])->issueType->name)->toBe('Bug');
});

test('REST and MCP answer 422 custom_fields_dropped until confirm: true; bulk names every item and saves nothing', function () {
    [, $token] = makeAgent($this->ann);
    $bug2 = makeIssue($this->web, $this->ann, ['title' => 'Two', 'type' => 'bug', 'custom_fields' => ['severity' => 'S2']]);
    $send = ' Send confirm: true to change it anyway.';
    asToken($token)->patchJson('/api/v1/issues/WEB-1', ['type' => 'task', 'version' => 1])
        ->assertUnprocessable()->assertJsonPath('errors', ['custom_fields_dropped' => [$this->question.$send]]);

    asToken($token)->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-1', 'version' => 1, 'type' => 'task'], ['key' => 'WEB-2', 'version' => 1, 'type' => 'task']]])
        ->assertUnprocessable()->assertJsonPath('errors', [
            'updates.0.custom_fields_dropped' => ["[updates.0] {$this->question}{$send}"],
            'updates.1.custom_fields_dropped' => ['[updates.1] Changing WEB-2 to Task removes Severity (S2).'.$send],
        ]);
    expect(Issue::where('issue_type_id', $this->ws->issueTypes()->where('key', 'task')->value('id'))->count())->toBe(0);

    $text = asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'update_issue', 'arguments' => ['issue' => 'WEB-1', 'version' => 1, 'type' => 'task']]])
        ->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
    expect($text)->toContain($this->question.$send);

    expect(mcpJson($token, 'update_issue', ['issue' => 'WEB-1', 'version' => 1, 'type' => 'task', 'confirm' => true])['type'])->toBe('Task');
    asToken($token)->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-2', 'version' => 1, 'type' => 'task', 'confirm' => true]]])->assertOk();
    expect(IssueFieldValue::count())->toBe(1)->and($bug2->fresh()->issueType->name)->toBe('Task');
});

test('web: the refusal comes back as custom_fields_dropped; with confirm it saves, and Undo restores type and values', function () {
    $this->actingAs($this->ann)->from(w('/issues/WEB-1'))->patch(w('/issues/WEB-1'), ['type' => 'Task', 'version' => 1])
        ->assertSessionHasErrors(['custom_fields_dropped' => $this->question]);

    $this->patch(w('/issues/WEB-1'), ['type' => 'Task', 'version' => 1, 'confirm' => true])->assertSessionHasNoErrors();
    expect(($this->out)())->toBe(['customer' => 'Acme']);

    $undo = session('undo');
    $this->patch($undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect(Issue::sole()->issueType->name)->toBe('Bug')
        ->and(($this->out)())->toBe(['severity' => 'S1', 'environment' => 'Production', 'customer' => 'Acme'])
        ->and(Activity::latest('id')->first())->action->toBe('undid');
});

test('web Undo of a field edit puts the old values back, clearing what was empty', function () {
    $this->actingAs($this->ann)->patch(w('/issues/WEB-1'), ['custom_fields' => ['Severity' => 'S3', 'environment' => null], 'version' => 1])->assertSessionHasNoErrors();
    expect(($this->out)())->toBe(['severity' => 'S3', 'customer' => 'Acme']);

    $undo = session('undo');
    $this->patch($undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect(($this->out)())->toBe(['severity' => 'S1', 'environment' => 'Production', 'customer' => 'Acme']);
});
