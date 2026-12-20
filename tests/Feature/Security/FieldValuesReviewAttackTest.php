<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\IssueFieldValue;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\WorkspaceMemberService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// Step 11 PR 2 review: attacks on custom field values (typing per kind, people, keys, retype, authz, conflicts, hidden
// issues, describe_issue_type). Every refusal must save nothing.

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->ws = $this->web->workspace;
    $this->bob = addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']), ProjectRole::Member);
    $this->olga = addMember($this->ops, User::factory()->create(['email' => 'olga@example.com', 'name' => 'Olga']), ProjectRole::Member);
    $types = app(IssueTypeService::class);
    $types->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, array_map(fn ($f) => ['field' => $f], [
        'severity', 'environment', 'browser_device', 'root_cause', 'business_value', 'target_launch_date', 'reviewer', 'approved', 'design_link', 'customer',
    ]));
    $types->setFields($this->ws->issueTypes()->where('key', 'task')->sole(), $this->ann, [['field' => 'customer']]);
    $this->issues = app(IssueService::class);
    $this->bug = makeIssue($this->web, $this->ann, ['title' => 'Crash', 'type' => 'bug', 'custom_fields' => ['severity' => 'S1', 'customer' => 'Acme']]);
    $this->opsBug = makeIssue($this->ops, $this->ann, ['title' => 'Ops crash', 'type' => 'bug', 'custom_fields' => ['customer' => 'HIDDEN-CUSTOMER', 'reviewer' => 'olga@example.com']]);
    [, $this->token] = makeAgent($this->ann);
    $this->rows = fn () => IssueFieldValue::where('issue_id', $this->bug->id)->count();
    // REST PATCH of WEB-1 at version 1; asserts a 422 keyed custom_fields.<key> and nothing saved.
    $this->refused = function (array $values, string $key) {
        asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => $values, 'version' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors("custom_fields.{$key}");
        expect(($this->rows)())->toBe(2)->and($this->bug->fresh()->version)->toBe(1);
    };
    // A raw JSON body (for literals PHP can't encode, like 1e400).
    $this->raw = function (string $body) {
        test()->flushHeaders();
        app('auth')->forgetGuards();

        return test()->call('PATCH', '/api/v1/issues/WEB-1', [], [], [], [
            'HTTP_AUTHORIZATION' => "Bearer {$this->token}", 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $body);
    };
});

test('URLs: javascript:, data:, JAVASCRIPT:, a leading space, a space or a newline inside are refused', function () {
    foreach (['javascript:alert(1)', 'JAVASCRIPT:alert(1)', ' javascript:alert(1)', 'data:text/html,<script>alert(1)</script>', 'https://exa mple.com',
        "https://example.com/\nx", 'java	script:alert(1)', 'https:', '//evil.example/x', 'vbscript:msgbox(1)'] as $url) {
        ($this->refused)(['design_link' => $url], 'design_link');
    }
});

test('numbers: 1e400 (raw JSON), "12abc", 1e16, true and a list are refused', function () {
    ($this->raw)('{"custom_fields":{"business_value":1e400},"version":1}')->assertUnprocessable()->assertJsonValidationErrors('custom_fields.business_value');
    ($this->raw)('{"custom_fields":{"business_value":-1e400},"version":1}')->assertUnprocessable()->assertJsonValidationErrors('custom_fields.business_value');
    foreach (['12abc', 1e16, true, [8], '0x1A', '1,000'] as $n) {
        ($this->refused)(['business_value' => $n], 'business_value');
    }
});

test('dates: 2027-02-30, 2027-13-01, a list, and a trailing newline are refused (a 422, never a 500)', function () {
    foreach (['2027-02-30', '2027-13-01', '2027-1-1', ['2027-01-31']] as $d) {
        ($this->refused)(['target_launch_date' => $d], 'target_launch_date');
    }
    // PCRE's $ matches before a final newline: the value must still be refused, not reach MySQL. REST's TrimStrings
    // middleware trims it to a valid date first, so the service (what MCP, bulk and change sets reach untrimmed) is asked.
    expect(fn () => $this->issues->update($this->bug->fresh(), $this->ann, ['custom_fields' => ['target_launch_date' => "2027-01-31\n"]]))
        ->toThrow(ValidationException::class, 'Target launch date takes a date like 2027-01-31.');
    expect(($this->rows)())->toBe(2);
});

test('selects: 21 values, a duplicate (any case), an option id instead of a name, an array or an object where a string goes', function () {
    ($this->refused)(['browser_device' => array_slice([...['Chrome', 'Firefox', 'Safari', 'Edge', 'iOS', 'Android'], ...array_fill(0, 15, 'Chrome')], 0, 21)], 'browser_device');
    ($this->refused)(['browser_device' => ['Chrome', 'CHROME']], 'browser_device');
    ($this->refused)(['browser_device' => [1, 2]], 'browser_device');
    ($this->refused)(['browser_device' => ['a' => 'Chrome']], 'browser_device');
    $severityS2 = collect(field($this->ws, 'severity')->options)->firstWhere('name', 'S2')['id'];
    ($this->refused)(['severity' => $severityS2], 'severity');
    ($this->refused)(['severity' => (string) $severityS2], 'severity');
    ($this->refused)(['severity' => ['S2']], 'severity');
    ($this->refused)(['severity' => ['name' => 'S2']], 'severity');
    ($this->refused)(['approved' => 'true'], 'approved');
    ($this->refused)(['approved' => 1], 'approved');
    ($this->refused)(['customer' => ['Acme']], 'customer');
    ($this->refused)(['root_cause' => ['x']], 'root_cause');
    ($this->refused)(['reviewer' => ['bob@example.com']], 'reviewer');
});

test('MCP: the same typing rules, an error and nothing saved', function () {
    foreach ([['design_link' => 'JAVASCRIPT:alert(1)'], ['business_value' => '12abc'], ['target_launch_date' => '2027-02-30'], ['severity' => 1]] as $values) {
        $text = asToken($this->token, ['Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'update_issue', 'arguments' => ['issue' => 'WEB-1', 'version' => 1, 'custom_fields' => $values]]])
            ->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
        expect($text)->toContain(array_key_first($values) === 'severity' ? 'Severity takes an option name' : '');
    }
    expect(($this->rows)())->toBe(2)->and($this->bug->fresh()->version)->toBe(1);
});

test('long text: 20,001 characters refused; 20,000 four-byte characters (over the TEXT column\'s bytes) a readable 422, never a 500', function () {
    ($this->refused)(['root_cause' => str_repeat('a', 20001)], 'root_cause');
    ($this->refused)(['root_cause' => str_repeat('😀', 20001)], 'root_cause');

    // Fix round 1 ruling (no migration): value_text is TEXT (65,535 bytes), so 20,000 emoji (80,000 bytes) are refused readably.
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['root_cause' => str_repeat('😀', 20000)], 'version' => 1])
        ->assertUnprocessable()->assertJsonPath('errors', ['custom_fields.root_cause' => ['Root cause is too long. Keep it under 20,000 characters (fewer with emoji).']]);
    // What fits in the column still saves and round-trips.
    $long = str_repeat('😀', 16383);
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['root_cause' => $long], 'version' => 1])
        ->assertOk()->assertJsonPath('data.custom_fields.root_cause', $long);
});

test('<script> in long and short text: raw JSON on REST, escaped on the page, sanitized in custom_fields_html', function () {
    $evil = "<script>alert('pwn')</script> [x](javascript:alert(1)) <img src=x onerror=alert(1)>";
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['root_cause' => $evil, 'customer' => $evil], 'version' => 1])
        ->assertOk()->assertJsonPath('data.custom_fields.root_cause', $evil)->assertJsonPath('data.custom_fields.customer', $evil);

    $page = $this->actingAs($this->ann)->get(w('/issues/WEB-1'))->assertOk();
    expect($page->getContent())->not->toContain("<script>alert('pwn')")->not->toContain('<img src=x onerror');
    $page->assertInertia(fn (Assert $p) => $p
        ->where('issue.custom_fields_html.root_cause', fn ($html) => ! str_contains($html, '<script') && ! str_contains($html, 'javascript:') && ! str_contains($html, 'onerror'))
        // Short text is never rendered as HTML.
        ->missing('issue.custom_fields_html.customer'));
});

test('user fields: someone outside the project, in another workspace, deactivated, an agent, or only in OPS is refused; OPS people are never listed', function () {
    joinWorkspace(User::factory()->create(['email' => 'out@example.com']));
    $stranger = User::factory()->create(['email' => 'stranger@example.com']);
    makeWorkspace($stranger, 'bravo');
    useWorkspace($this->ws, $this->ann);
    $carol = addMember($this->web, User::factory()->create(['email' => 'carol@example.com']), ProjectRole::Member);
    app(WorkspaceMemberService::class)->deactivate($this->ws, $this->ann, $carol);
    [$robot] = makeAgent($this->ann, name: 'Robo');

    foreach (['out@example.com', 'stranger@example.com', 'carol@example.com', 'Robo', (string) $robot->id, 'olga@example.com'] as $who) {
        $res = asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['reviewer' => $who], 'version' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('custom_fields.reviewer');
        // The list of valid people names WEB's active members only (the echoed input aside).
        $listed = substr($res->json('errors')['custom_fields.reviewer'][0], strpos($res->json('errors')['custom_fields.reviewer'][0], 'takes one of:'));
        expect($listed)->toBe('takes one of: ann@example.com, bob@example.com.')->and($res->getContent())->not->toContain('Olga');
    }
    expect(($this->rows)())->toBe(2);
});

test('field keys: another workspace\'s key answers like an unknown one; archived and off-type fields are refused', function () {
    $stranger = User::factory()->create(['email' => 'stranger@example.com']);
    $b = makeWorkspace($stranger, 'bravo');
    app(CustomFieldService::class)->create($b, $stranger, ['name' => 'Bravo secret', 'type' => 'short_text']);
    useWorkspace($this->ws, $this->ann);

    $err = fn (string $key) => str_replace($key, '§', json_encode(asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => [$key => 'x'], 'version' => 1])->assertUnprocessable()->json('errors')));
    expect($err('bravo_secret'))->toBe($err('zz_nothing'))->not->toContain('Bravo');

    app(CustomFieldService::class)->archive(field($this->ws, 'environment'), $this->ann);
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['environment' => 'Production'], 'version' => 1])
        ->assertUnprocessable()->assertJsonPath('errors', ['custom_fields.environment' => ['Environment is archived.']]);
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['effort' => 'S'], 'version' => 1])
        ->assertUnprocessable()->assertJsonPath('errors', fn ($e) => str_starts_with($e['custom_fields.effort'][0], "Effort isn't a field of Bug."));
    expect(($this->rows)())->toBe(2)->and($this->bug->fresh()->version)->toBe(1);
});

test('a retype that drops values saves nothing without confirm on web, REST and MCP; with confirm it drops them and Undo brings them back', function () {
    $unchanged = fn () => expect($this->bug->fresh()->issueType->key)->toBe('bug')->and(($this->rows)())->toBe(2)->and($this->bug->fresh()->version)->toBe(1);

    $this->actingAs($this->ann)->from(w('/issues/WEB-1'))->patch(w('/issues/WEB-1'), ['type' => 'Task', 'version' => 1])->assertSessionHasErrors('custom_fields_dropped');
    $unchanged();
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['type' => 'task', 'version' => 1])->assertUnprocessable()->assertJsonValidationErrors('custom_fields_dropped');
    $unchanged();
    // Even combined with a value for the new type, and with confirm: false.
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['type' => 'task', 'custom_fields' => ['customer' => 'Other'], 'confirm' => false, 'version' => 1])->assertUnprocessable();
    $unchanged();
    $text = asToken($this->token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'update_issue', 'arguments' => ['issue' => 'WEB-1', 'version' => 1, 'type' => 'task']]])
        ->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
    expect($text)->toContain('removes Severity (S1)');
    $unchanged();

    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->actingAs($this->ann)->patch(w('/issues/WEB-1'), ['type' => 'Task', 'version' => 1, 'confirm' => true])->assertSessionHasNoErrors();
    expect(($this->rows)())->toBe(1);
    $undo = session('undo');
    $this->patch($undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect($this->bug->fresh()->issueType->key)->toBe('bug')
        ->and(IssueFieldValue::where('issue_id', $this->bug->id)->count())->toBe(2);

    // A tampered Undo (a value the signature doesn't cover) is refused, so restoring mode can't be reached from input.
    $this->patch($undo['url'], [...$undo['data'], 'custom_fields' => ['environment' => 'Production']])->assertSessionHasErrors('undo');
});

test('viewers and read-only tokens never write a value (web, REST, MCP)', function () {
    $vic = addMember($this->web, User::factory()->create(['email' => 'vic@example.com']), ProjectRole::Viewer);
    $this->actingAs($vic)->patch(w('/issues/WEB-1'), ['custom_fields' => ['severity' => 'S4'], 'version' => 1])->assertForbidden();
    [, $readOnly] = makeAgent($this->ann, AgentLevel::Read);
    asToken($readOnly)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['severity' => 'S4'], 'version' => 1])->assertForbidden();
    asToken($readOnly)->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'bug', 'custom_fields' => ['severity' => 'S4']])->assertForbidden();
    asToken($readOnly, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'update_issue', 'arguments' => ['issue' => 'WEB-1', 'version' => 1, 'custom_fields' => ['severity' => 'S4']]]])
        ->assertOk()->assertJsonPath('result.isError', true);

    expect(IssueFieldValue::where('issue_id', $this->bug->id)->where('custom_field_id', field($this->ws, 'severity')->id)->value('value_number'))->toBe('1.0000')
        ->and(Issue::count())->toBe(2)->and($this->bug->fresh()->version)->toBe(1);
});

test('a stale version is a 409 on REST and an error on MCP; nothing is saved', function () {
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['severity' => 'S2'], 'version' => 1])->assertOk();
    asToken($this->token)->patchJson('/api/v1/issues/WEB-1', ['custom_fields' => ['severity' => 'S3'], 'version' => 1])->assertStatus(409);
    asToken($this->token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'update_issue', 'arguments' => ['issue' => 'WEB-1', 'version' => 1, 'custom_fields' => ['severity' => 'S4']]]])
        ->assertOk()->assertJsonPath('result.isError', true);

    asToken($this->token)->getJson('/api/v1/issues/WEB-1')->assertJsonPath('data.custom_fields.severity', 'S2')->assertJsonPath('data.version', 2);
});

test('values of hidden issues never reach a reader: REST lists and search, get, MCP get_issue and search_issues, the web search', function () {
    asWorkspaceMember($this->bob);
    [, $bobToken] = makeAgent($this->bob);
    foreach (['/api/v1/issues?q=crash&per_page=100', '/api/v1/issues?per_page=100', '/api/v1/me/issues'] as $uri) {
        expect(asToken($bobToken)->getJson($uri)->assertOk()->getContent())->not->toContain('HIDDEN-CUSTOMER')->not->toContain('olga@');
    }
    asToken($bobToken)->getJson('/api/v1/issues/OPS-1')->assertNotFound();
    asToken($bobToken)->getJson('/api/v1/projects/OPS/issues')->assertNotFound();
    foreach ([['get_issue', ['issue' => 'OPS-1', 'fields' => 'custom_fields']], ['search_issues', ['filter' => ['q' => 'crash']]]] as [$tool, $args]) {
        $body = asToken($bobToken, ['Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]])->assertOk()->getContent();
        expect($body)->not->toContain('HIDDEN-CUSTOMER')->not->toContain('olga@');
    }

    $this->flushHeaders();
    app('auth')->forgetGuards();
    $page = $this->actingAs($this->bob)->get(w('/search?q=crash'))->assertOk();
    expect($page->getContent())->not->toContain('HIDDEN-CUSTOMER')->not->toContain('olga@');
});

test('describe_issue_type: an unknown type lists only this workspace\'s names; an archived field is left out; another workspace\'s type is unknown', function () {
    $stranger = User::factory()->create(['email' => 'stranger@example.com']);
    $b = makeWorkspace($stranger, 'bravo');
    app(IssueTypeService::class)->create($b, $stranger, ['name' => 'Bravo Kind', 'icon' => 'Bug', 'color' => 'teal', 'level' => 0]);
    useWorkspace($this->ws, $this->ann);
    app(CustomFieldService::class)->archive(field($this->ws, 'environment'), $this->ann);
    [, $readOnly] = makeAgent($this->ann, AgentLevel::Read);

    $props = mcpJson($readOnly, 'describe_issue_type', ['type' => 'bug'])['schema']['properties'];
    expect(array_keys($props))->not->toContain('environment')->toContain('severity');
    asToken($readOnly)->getJson('/api/v1/issue-types/Bug')->assertOk()->assertJsonMissingPath('data.schema.properties.environment');

    foreach (['Bravo Kind', 'nope'] as $ref) {
        $res = asToken($readOnly)->getJson('/api/v1/issue-types/'.rawurlencode($ref))->assertNotFound();
        expect($res->json('errors.type.0'))->toBe("Unknown type \"{$ref}\". Types in this workspace: Initiative, Epic, Story, Task, Bug, Sub-task.");
    }
    $text = asToken($readOnly, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'describe_issue_type', 'arguments' => ['type' => 'Bravo Kind']]])
        ->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
    expect($text)->toContain('Unknown type "Bravo Kind". Types in this workspace: Initiative, Epic, Story, Task, Bug, Sub-task.');
});
