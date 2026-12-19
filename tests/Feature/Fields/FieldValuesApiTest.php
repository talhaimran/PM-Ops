<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\IssueFieldValue;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\CustomFieldService;
use App\Services\FieldValueService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\ProjectService;
use Illuminate\Support\Facades\Queue;

// Step 11 PR 2 (11-R10, 11-R13): `custom_fields` on REST, MCP, bulk and the web; versions and conflicts as any edit;
// webhooks name people; viewers and read-only tokens never write.

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    $this->bob = addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']), ProjectRole::Member);
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann,
        array_map(fn ($f) => ['field' => $f], ['severity', 'browser_device', 'reviewer', 'approved', 'business_value', 'target_launch_date', 'design_link']));
    makeIssue($this->web, $this->ann, ['title' => 'Crash', 'type' => 'bug']);
    [, $this->token] = makeAgent($this->ann);
    $this->values = ['severity' => 'S2', 'browser_device' => ['Chrome', 'iOS'], 'reviewer' => 'bob@example.com', 'approved' => true,
        'business_value' => 8, 'target_launch_date' => '2027-01-31', 'design_link' => 'https://example.com/d'];
    $this->expected = [...$this->values, 'reviewer' => ['name' => 'Bob', 'email' => 'bob@example.com']];
});

test('REST: update with version, read back on get, list and the fields selector; a stale version is a 409 naming the change', function () {
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => $this->values, 'version' => 1])
        ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.custom_fields', $this->expected);
    asToken($this->token)->getJson('/api/v1/issues/WEB-1?fields=custom_fields')->assertOk()->assertExactJson(['data' => ['key' => 'WEB-1', 'version' => 2, 'custom_fields' => $this->expected]]);
    asToken($this->token)->getJson('/api/v1/projects/WEB/issues')->assertOk()->assertJsonPath('data.0.custom_fields', $this->expected);

    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['severity' => 'S1']])->assertUnprocessable()->assertJsonValidationErrors('version');
    $conflict = asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['severity' => 'S1'], 'version' => 1])->assertStatus(409);
    expect(collect($conflict->json('changes'))->firstWhere('field', 'field:severity'))->toMatchArray(['from' => null, 'to' => 'S2'])
        ->and($conflict->json('issue.custom_fields.severity'))->toBe('S2');
});

test('an issue without values outputs an empty object', function () {
    $json = asToken($this->token)->getJson('/api/v1/issues/WEB-1')->assertOk()->getContent();

    expect($json)->toContain('"custom_fields":{}');
});

test('MCP: create_issue, update_issue and the get_issue fields selector', function () {
    $created = mcpJson($this->token, 'create_issue', ['project' => 'WEB', 'title' => 'New', 'type' => 'bug', 'custom_fields' => $this->values]);
    expect($created['custom_fields'])->toBe($this->expected);

    $updated = mcpJson($this->token, 'update_issue', ['issue' => 'WEB-2', 'version' => 1, 'custom_fields' => ['severity' => 'S4', 'reviewer' => null]]);
    $after = [...$this->expected, 'severity' => 'S4'];
    unset($after['reviewer']);
    expect($updated['custom_fields'])->toBe($after)
        ->and(mcpJson($this->token, 'get_issue', ['issue' => 'WEB-2', 'fields' => 'custom_fields']))->toBe(['key' => 'WEB-2', 'version' => 2, 'custom_fields' => $after]);
});

test('bulk create and bulk update take custom_fields per item, over REST and MCP', function () {
    asToken($this->token)->postJson('/api/v1/projects/WEB/issues/bulk', ['issues' => [['title' => 'a', 'type' => 'bug', 'custom_fields' => ['severity' => 'S1']], ['title' => 'b']]])
        ->assertCreated()->assertJsonPath('data.0.custom_fields', ['severity' => 'S1']);
    asToken($this->token)->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-1', 'version' => 1, 'custom_fields' => ['approved' => true]], ['key' => 'WEB-2', 'version' => 1, 'custom_fields' => ['severity' => 'S3']]]])
        ->assertOk()->assertJsonPath('data.0.custom_fields', ['approved' => true])->assertJsonPath('data.1.custom_fields', ['severity' => 'S3']);

    $text = asToken($this->token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'bulk_update_issues', 'arguments' => ['updates' => [['key' => 'WEB-1', 'version' => 2, 'custom_fields' => ['business_value' => '12abc']]]]]])
        ->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
    expect($text)->toContain('[updates.0] Business value takes a number');
    mcpJson($this->token, 'bulk_create_issues', ['project' => 'WEB', 'issues' => [['title' => 'c', 'type' => 'bug', 'custom_fields' => ['severity' => 'S2']]]]);
    asToken($this->token)->getJson('/api/v1/issues/WEB-4')->assertJsonPath('data.custom_fields', ['severity' => 'S2']);
});

test('web: a field edit saves and flashes Undo', function () {
    $this->actingAs($this->ann)->patch(w('/issues/WEB-1'), ['custom_fields' => ['severity' => 'S3', 'approved' => true], 'version' => 1])->assertSessionHasNoErrors();

    expect(session('undo.message'))->toBe('WEB-1 updated')
        ->and(IssueFieldValue::count())->toBe(2)->and(Issue::sole()->version)->toBe(2);
});

test('viewers, read-only agents and archived projects never write a value', function () {
    $vic = addMember($this->web, User::factory()->create(['email' => 'vic@example.com']), ProjectRole::Viewer);
    $this->actingAs($vic)->patch(w('/issues/WEB-1'), ['custom_fields' => ['severity' => 'S1'], 'version' => 1])->assertForbidden();
    [, $readOnly] = makeAgent($this->ann, AgentLevel::Read);
    asToken($readOnly)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['severity' => 'S1'], 'version' => 1])->assertForbidden();
    app(ProjectService::class)->archive($this->web, $this->ann);
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['severity' => 'S1'], 'version' => 1])->assertForbidden();

    expect(IssueFieldValue::count())->toBe(0);
});

test('the issue.updated webhook carries the change and the values with people by name, never an email', function () {
    makeWebhook($this->web, $this->ann);
    app(IssueService::class)->update(Issue::sole(), $this->ann, ['custom_fields' => ['reviewer' => 'bob@example.com', 'severity' => 'S1']]);

    $payload = WebhookDelivery::where('event', 'issue.updated')->latest('id')->firstOrFail()->payload;
    expect($payload['changes']['field:reviewer'])->toEqual(['from' => null, 'to' => 'Bob'])
        ->and($payload['changes']['field:severity'])->toEqual(['from' => null, 'to' => 'S1'])
        ->and($payload['issue']['custom_fields'])->toEqual(['severity' => 'S1', 'reviewer' => ['name' => 'Bob']])
        ->and(json_encode($payload))->not->toContain('@example.com');
});

test('numbers: at most 15 digits, 4 after the point; stored, read (REST, MCP) and logged exactly in one normal form', function () {
    // [sent, normal form]: leading zeros and trailing zeros after the point don't count, so 0012.50 is 12.5.
    foreach ([['99999999999.9999', '99999999999.9999'], ['999999999999999', '999999999999999'], ['-0.0001', '-0.0001'], ['0012.50', '12.5'], ['-0', '0']] as [$sent, $n]) {
        asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['business_value' => $sent], 'version' => Issue::sole()->version])->assertOk();
        expect(CustomFieldService::number(IssueFieldValue::sole()->value_number))->toBe($n)
            ->and(asToken($this->token)->getJson('/api/v1/issues/WEB-1?fields=custom_fields')->assertOk()->getContent())->toContain('"business_value":'.$n.'}')
            ->and(mcpJson($this->token, 'get_issue', ['issue' => 'WEB-1'])['custom_fields']['business_value'])->toBe(str_contains($n, '.') ? (float) $n : (int) $n);
    }
    foreach (['9999999999999999', '1234567890123.4567', '12345678901.12345', '0.00001', 1e16, '1e3'] as $bad) {
        asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['business_value' => $bad], 'version' => Issue::sole()->version])
            ->assertUnprocessable()->assertJsonValidationErrors(['custom_fields.business_value' => 'Business value takes a number with at most 15 digits, up to 4 after the point.']);
    }
});

test('a nearby number is a change: logged with both exact values and the version bumped', function () {
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['business_value' => 12345678901.1234], 'version' => 1])->assertOk();
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['business_value' => 12345678901.1235], 'version' => 2])
        ->assertOk()->assertJsonPath('data.version', 3);
    expect(Issue::sole()->activities()->latest('id')->first()->changes['field:business_value'])->toEqual(['from' => '12345678901.1234', 'to' => '12345678901.1235']);
    // The same value again is no change.
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['business_value' => '12345678901.12350'], 'version' => 3])->assertOk()->assertJsonPath('data.version', 3);
});

test('a 15-digit default, a clone and an Undo keep every digit', function () {
    $bug = $this->ws->issueTypes()->where('key', 'bug')->sole();
    app(IssueTypeService::class)->setFields($bug, $this->ann, [['field' => 'business_value', 'default' => '99999999999.9999']]);
    expect(app(FieldValueService::class)->schema($bug)['properties']->business_value['default'])->toBe(99999999999.9999);
    $made = app(IssueService::class)->create($this->web, $this->ann, ['title' => 'Default', 'type' => 'bug']);
    expect(app(FieldValueService::class)->present($made->fresh())['business_value'])->toBe(99999999999.9999);

    $issue = Issue::where('number', 1)->sole();
    app(IssueService::class)->update($issue, $this->ann, ['custom_fields' => ['business_value' => '-12345678901.1234']]);
    $clone = app(IssueService::class)->clone($issue->fresh(), $this->ann);
    expect(IssueFieldValue::where('issue_id', $clone->id)->sole()->value_number)->toBe('-12345678901.1234');

    // Undo sends back what UndoService captured before the edit.
    $before = app(FieldValueService::class)->input($issue->fresh(), refs: ['business_value']);
    app(IssueService::class)->update($issue->fresh(), $this->ann, ['custom_fields' => ['business_value' => 1]]);
    app(IssueService::class)->update($issue->fresh(), $this->ann, ['custom_fields' => $before], 'undid');
    expect(IssueFieldValue::where('issue_id', $issue->id)->sole()->value_number)->toBe('-12345678901.1234');
});
