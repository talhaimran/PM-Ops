<?php

use App\Enums\ProjectRole;
use App\Http\Resources\IssueResource;
use App\Models\Issue;
use App\Models\IssueFieldValue;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\MembershipService;
use App\Services\WorkspaceMemberService;
use Illuminate\Validation\ValidationException;

// Step 11 PR 2 (11-R11, 11-R17): defaults fill fields not sent on create, then empty required fields are refused on every
// create path; a clone copies the live fields of its type.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    $this->bob = addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']), ProjectRole::Member);
    $this->bugType = $this->ws->issueTypes()->where('key', 'bug')->sole();
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, [
        ['field' => 'severity', 'required' => true],
        ['field' => 'environment', 'default' => 'Staging'],
        ['field' => 'approved', 'default' => true],
        ['field' => 'reviewer'],
        ['field' => 'business_value', 'default' => 5],
    ]);
    $this->issues = app(IssueService::class);
    $this->required = 'Severity is required for Bug. Options: S1, S2, S3, S4.';
    $this->out = fn (Issue $issue) => json_decode(json_encode((new IssueResource($issue->fresh()))->resolve()['custom_fields']), true);
});

test('create fills defaults for fields not sent and refuses an empty required field; sending null skips a default', function () {
    expect(fn () => $this->issues->create($this->web, $this->ann, ['title' => 'x', 'type' => 'bug']))->toThrow(ValidationException::class, $this->required)
        ->and(fn () => $this->issues->create($this->web, $this->ann, ['title' => 'x', 'type' => 'bug', 'custom_fields' => ['severity' => null]]))->toThrow(ValidationException::class, $this->required);

    $issue = $this->issues->create($this->web, $this->ann, ['title' => 'x', 'type' => 'bug', 'custom_fields' => ['severity' => 'S2', 'approved' => null]]);
    expect(($this->out)($issue))->toBe(['severity' => 'S2', 'environment' => 'Staging', 'business_value' => 5])
        // A Task has none of these fields: nothing is filled or required.
        ->and(($this->out)($this->issues->create($this->web, $this->ann, ['title' => 'y'])))->toBe([])
        ->and(Issue::count())->toBe(2);
});

test('updates may clear a required field; a retype doesn\'t check required', function () {
    $task = $this->issues->create($this->web, $this->ann, ['title' => 'y']);
    $bug = $this->issues->create($this->web, $this->ann, ['title' => 'x', 'type' => 'bug', 'custom_fields' => ['severity' => 'S2']]);

    expect($this->issues->update($bug, $this->ann, ['custom_fields' => ['severity' => null]])->version)->toBe(2)
        ->and($this->issues->update($task, $this->ann, ['type' => 'bug'])->issueType->name)->toBe('Bug')
        ->and(($this->out)($task))->toBe([]);
});

test('REST, MCP and bulk create (per item) refuse the empty required field with the same message', function () {
    [, $token] = makeAgent($this->ann);
    asToken($token)->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'Bug'])
        ->assertUnprocessable()->assertJsonPath('errors', ['custom_fields.severity' => [$this->required]]);
    asToken($token)->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'Bug', 'custom_fields' => ['severity' => 'S1']])
        ->assertCreated()->assertJsonPath('data.custom_fields', ['severity' => 'S1', 'environment' => 'Staging', 'approved' => true, 'business_value' => 5]);
    asToken($token)->postJson('/api/v1/projects/WEB/issues/bulk', ['issues' => [['title' => 'a', 'type' => 'bug', 'custom_fields' => ['severity' => 'S3']], ['title' => 'b', 'type' => 'bug']]])
        ->assertUnprocessable()->assertJsonPath('errors', ['issues.1.custom_fields.severity' => ["[issues.1] {$this->required}"]]);

    $text = asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_issue', 'arguments' => ['project' => 'WEB', 'title' => 'x', 'type' => 'bug']]])
        ->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
    expect($text)->toContain($this->required)
        ->and(mcpJson($token, 'create_issue', ['project' => 'WEB', 'title' => 'x', 'type' => 'bug', 'custom_fields' => ['severity' => 'S4']])['custom_fields'])
        ->toBe(['severity' => 'S4', 'environment' => 'Staging', 'approved' => true, 'business_value' => 5])
        ->and(Issue::count())->toBe(2);
});

test('the web form refuses it under custom_fields.severity', function () {
    $this->actingAs($this->ann)->from(w('/projects/WEB'))->post(w('/projects/WEB/issues'), ['title' => 'x', 'type' => 'Bug'])
        ->assertSessionHasErrors(['custom_fields.severity' => $this->required]);
    expect(Issue::count())->toBe(0);
});

test('clone copies the live fields of its type: not archived or hidden ones, not a person who left the project', function () {
    $carol = addMember($this->web, User::factory()->create(['email' => 'carol@example.com', 'name' => 'Carol']), ProjectRole::Member);
    $bug = $this->issues->create($this->web, $this->ann, ['title' => 'x', 'type' => 'bug', 'custom_fields' => ['severity' => 'S1', 'environment' => 'Production', 'approved' => null, 'reviewer' => 'carol@example.com']]);
    // A value of a field no longer on Bug (hidden) and of an archived field stay on the original only.
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, [['field' => 'severity', 'required' => true], ['field' => 'environment'], ['field' => 'approved', 'default' => true], ['field' => 'reviewer'], ['field' => 'business_value', 'default' => 5], ['field' => 'customer']]);
    $this->issues->update($bug, $this->ann, ['custom_fields' => ['customer' => 'Acme']]);
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, [['field' => 'severity', 'required' => true], ['field' => 'environment'], ['field' => 'approved', 'default' => true], ['field' => 'reviewer'], ['field' => 'business_value', 'default' => 5]]);
    app(CustomFieldService::class)->archive(field($this->ws, 'environment'), $this->ann);
    app(MembershipService::class)->remove($this->web, $carol);

    $clone = $this->issues->clone($bug->fresh(), $this->ann);
    // No default refills what the original has empty (approved); business_value got its default when the original was made.
    expect(($this->out)($clone))->toBe(['severity' => 'S1', 'business_value' => 5])
        ->and(IssueFieldValue::where('issue_id', $clone->id)->count())->toBe(2);
});

test('clone refuses while the original lacks a required value, naming the original', function () {
    $task = $this->issues->create($this->web, $this->ann, ['title' => 'y']);
    $this->issues->update($task, $this->ann, ['type' => 'bug']);

    expect(fn () => $this->issues->clone($task->fresh(), $this->ann))->toThrow(ValidationException::class, 'Set Severity on WEB-1 first, then clone it.')
        ->and(Issue::count())->toBe(1);
});

test('clone of an issue whose required person left says who, and what to change', function () {
    $ann2 = addMember($this->web, User::factory()->create(['email' => 'zed@example.com', 'name' => 'Zed']), ProjectRole::Member);
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, [['field' => 'severity'], ['field' => 'reviewer', 'required' => true]]);
    $bug = $this->issues->create($this->web, $this->ann, ['title' => 'x', 'type' => 'bug', 'custom_fields' => ['reviewer' => 'zed@example.com']]);
    app(MembershipService::class)->remove($this->web, $ann2);

    expect(fn () => $this->issues->clone($bug->fresh(), $this->ann))->toThrow(ValidationException::class,
        "Zed (zed@example.com) on {$bug->key} is no longer a member of WEB, so Reviewer can't be copied. Change Reviewer on {$bug->key} to a current member, then clone it.");
});

test('cleanup A5: a deactivated person is still a member, so a clone copies them', function () {
    $zed = addMember($this->web, User::factory()->create(['email' => 'zed@example.com', 'name' => 'Zed']), ProjectRole::Member);
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, [['field' => 'severity'], ['field' => 'reviewer', 'required' => true]]);
    $bug = $this->issues->create($this->web, $this->ann, ['title' => 'x', 'type' => 'bug', 'custom_fields' => ['reviewer' => 'zed@example.com']]);
    app(WorkspaceMemberService::class)->deactivate($this->ws, $this->ann, $zed);

    expect(($this->out)($this->issues->clone($bug->fresh(), $this->ann)))->toBe(['reviewer' => ['name' => 'Zed', 'email' => 'zed@example.com']]);
});
