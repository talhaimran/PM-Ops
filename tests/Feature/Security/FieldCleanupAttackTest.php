<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\User;
use App\Services\AgentRunService;
use App\Services\Ai\RunTools;
use App\Services\CustomFieldService;
use App\Services\DashboardService;
use App\Services\FieldValueService;
use App\Services\IssueTypeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

// Step 11 cleanup PR A review: attacks on the field fixes (403 before 422, breakdown refusal, CR1 none, IDN links,
// the 50-ref cap, CSV mapping duplicates, run proposals checked against the right type, CR2 total cap).

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->ws = $this->web->workspace;
    $this->pat = asWorkspaceMember(addMember($this->web, User::factory()->create(['email' => 'pat@example.com', 'name' => 'Pat']), ProjectRole::Member));
    $this->vic = addMember($this->web, User::factory()->create(['email' => 'vic@example.com', 'name' => 'Vic']), ProjectRole::Viewer);
    $this->bugType = $this->ws->issueTypes()->where('key', 'bug')->sole();
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, [['field' => 'severity'], ['field' => 'design_link']]);

    // Another workspace with its own select field, archived fields and a custom type: never named or counted here.
    $this->eve = User::factory()->create(['email' => 'eve@example.com']);
    $this->theirs = makeWorkspace($this->eve, 'theirs');
    $this->theirField = app(CustomFieldService::class)->create($this->theirs, $this->eve, ['name' => 'Squad Secret', 'type' => 'select', 'options' => ['Red']]);
    app(CustomFieldService::class)->create($this->theirs, $this->eve, ['name' => 'Their Archived', 'type' => 'number']);
    app(CustomFieldService::class)->archive(field($this->theirs, 'their_archived'), $this->eve);
    app(IssueTypeService::class)->create($this->theirs, $this->eve, ['name' => 'Secret Kind', 'level' => 0, 'icon' => 'bug', 'color' => 'coral']);
    useWorkspace($this->ws);

    $this->mcpRaw = function (string $token, string $tool, array $arguments) {
        return asToken($token, ['Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]]);
    };
});

test('a Viewer or Member gets 403 (never a 422 describing the form) on preset, field save and type fields with junk bodies', function () {
    $tier = field($this->ws, 'severity');
    foreach ([$this->vic, $this->pat] as $person) {
        $this->actingAs($person);
        $this->postJson(w('/settings/issue-types/presets'), ['preset' => ['x' => 1]])->assertForbidden();
        $this->postJson(w('/settings/issue-types/presets'), [])->assertForbidden();
        $this->postJson(w('/settings/fields'), ['name' => str_repeat('x', 500), 'type' => ['array'], 'options' => 'nope'])->assertForbidden();
        $this->patchJson(w("/settings/fields/{$tier->id}"), ['name' => ['x'], 'options' => str_repeat('x', 10)])->assertForbidden();
        $this->putJson(w("/settings/issue-types/{$this->bugType->id}/fields"), ['fields' => [['field' => ['x']]]])->assertForbidden();
        $this->putJson(w("/settings/issue-types/{$this->bugType->id}/fields"), [])->assertForbidden();
    }
    expect(field($this->ws, 'severity')->name)->toBe('Severity');
});

test('a read-only token cannot reach the field settings forms at all', function () {
    [, $token] = makeAgent($this->ann, AgentLevel::Read);
    asToken($token)->postJson(w('/settings/issue-types/presets'), ['preset' => 'spike'])->assertStatus(401);
    expect($this->ws->issueTypes()->where('name', 'Spike')->exists())->toBeFalse();
});

test('the breakdown refusal lists only this workspace\'s single-selects, never another workspace\'s', function () {
    $dashboards = app(DashboardService::class);
    $d = $dashboards->create($this->ann, ['name' => 'Mine']);
    foreach (['field:design_link', 'field:browser_device', 'field:squad_secret', "field:{$this->theirField->key}"] as $by) {
        try {
            $dashboards->addWidget($d, $this->ann, 'breakdown', ['project' => 'WEB', 'by' => $by]);
            $this->fail("{$by} was accepted");
        } catch (ValidationException $e) {
            // An unknown ref is echoed back (the caller's own input); the lists name only this workspace's fields.
            expect(json_encode($e->errors()))->not->toContain('Squad Secret')->not->toContain('Their Archived');
        }
    }
});

test('a dashboard saved with a multi-select breakdown still loads on REST, with the refusal and no other workspace\'s names', function () {
    $dashboards = app(DashboardService::class);
    $d = $dashboards->create($this->ann, ['name' => 'Mine']);
    $w = $dashboards->addWidget($d, $this->ann, 'breakdown', ['project' => 'WEB', 'by' => 'field:severity']);
    $w->update(['settings' => [...$w->settings, 'by' => 'field:browser_device']]);

    apiAs($this->ann);
    $json = $this->getJson("/api/v1/dashboards/{$d->id}")->assertOk()->json();
    expect(json_encode($json))->toContain('Breakdowns take single-select fields')->not->toContain('Squad Secret');
});

test('none on a field never counts another project\'s hidden issues or issues whose type lacks the field; breakdown None agrees', function () {
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'title' => 'web empty']);
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'title' => 'web s1', 'custom_fields' => ['severity' => 'S1']]);
    makeIssue($this->web, $this->ann, ['type' => 'task', 'title' => 'web task']);
    foreach (range(1, 3) as $n) {
        makeIssue($this->ops, $this->ann, ['type' => 'bug', 'title' => "OPS-SECRET {$n}"]);
    }

    apiAs($this->pat);
    $q = fn (array $f) => $this->getJson('/api/v1/issues?'.http_build_query(['custom_fields' => $f]))->assertOk();
    expect(collect($q(['severity' => ['none']])->json('data'))->pluck('title')->all())->toBe(['web empty']);
    expect(json_encode($q(['severity' => ['none', 'S1']])->json()))->not->toContain('OPS-SECRET');

    $dashboards = app(DashboardService::class);
    $d = $dashboards->create($this->pat, ['name' => 'Pat']);
    $rows = $dashboards->widgetData($dashboards->addWidget($d, $this->pat, 'breakdown', ['project' => 'WEB', 'by' => 'field:severity']), $this->pat)['data']['rows'];
    expect($rows)->toBe([['label' => 'S1', 'count' => 1], ['label' => 'None', 'count' => 1]]);
});

test('links: only http(s) gets through, whatever the host spelling; international hosts are kept as typed', function () {
    apiAs($this->ann);
    $create = fn (string $url) => $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'bug', 'custom_fields' => ['design_link' => $url]]);

    foreach ([
        'javascript:alert(1)',
        'JaVaScRiPt://bücher.example/%0aalert(1)',
        'javascript://xn--bcher-kva.example/%0aalert(1)',
        'data:text/html;base64,PHNjcmlwdD4=',
        'vbscript:msgbox(1)',
        'ftp://bücher.example/x',
        '//bücher.example/x',
        'https:bücher.example',
        'https://bücher.example/a b',
        "https://bücher.example/\x00x",
        "https://bücher.example/\njavascript:alert(1)",
        'https://bü cher.example/',
        'https://',
        'https://ü@',
        'https://'.str_repeat('ü', 300).'.example/',
    ] as $bad) {
        $create($bad)->assertUnprocessable()->assertJsonValidationErrors('custom_fields.design_link');
    }

    foreach (['https://bücher.example/x', 'https://xn--bcher-kva.example/x', 'http://xn--bcher-kva.bücher.example/'] as $good) {
        $key = $create($good)->assertCreated()->json('data.key');
        expect($this->getJson("/api/v1/issues/{$key}")->json('data.custom_fields.design_link'))->toBe($good);
    }
});

test('51 field refs are refused on REST create, REST and MCP filters, and run proposals; never a 500 and nothing written', function () {
    $refs = array_fill_keys(array_map(fn ($i) => "f{$i}", range(1, 51)), 'x');
    [, $token] = makeAgent($this->ann, AgentLevel::Write);

    asToken($token)->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'bug', 'custom_fields' => $refs])->assertUnprocessable();
    asToken($token)->getJson('/api/v1/issues?'.http_build_query(['custom_fields' => $refs]))->assertUnprocessable();
    ($this->mcpRaw)($token, 'search_issues', ['filter' => ['custom_fields' => $refs]])->assertOk()->assertJsonPath('result.isError', true);
    ($this->mcpRaw)($token, 'create_issue', ['project' => 'WEB', 'title' => 'x', 'type' => 'bug', 'custom_fields' => $refs])->assertOk()->assertJsonPath('result.isError', true);

    $bug = makeIssue($this->web, $this->ann, ['type' => 'bug', 'title' => 'Login fails']);
    [$agent] = makeAgent($this->ann, AgentLevel::Write, name: 'Helper');
    aiReady($this->ws);
    $run = app(AgentRunService::class)->start($this->ann, $agent, $bug, null, 'Triage this bug.');
    $tools = app(RunTools::class);
    expect($tools->call($run, 'propose_fields', ['custom_fields' => $refs]))->toHaveKey('error')
        ->and($tools->call($run, 'propose_child_issue', ['title' => 'c', 'custom_fields' => $refs]))->toHaveKey('error')
        ->and($run->changes()->count())->toBe(0)
        ->and(Issue::count())->toBe(1);
});

test('run proposals: a type from another workspace, an unknown type or a field of the wrong type is refused at proposal time, naming nothing of theirs', function () {
    $bug = makeIssue($this->web, $this->ann, ['type' => 'bug', 'title' => 'Login fails']);
    [$agent] = makeAgent($this->ann, AgentLevel::Write, name: 'Helper');
    aiReady($this->ws);
    $run = app(AgentRunService::class)->start($this->ann, $agent, $bug, null, 'Triage this bug.');
    $tools = app(RunTools::class);

    $results = [
        $tools->call($run, 'propose_fields', ['type' => 'Secret Kind', 'custom_fields' => ['severity' => 'S1']]),
        $tools->call($run, 'propose_fields', ['type' => 'Task', 'custom_fields' => ['severity' => 'S1']]),
        $tools->call($run, 'propose_fields', ['custom_fields' => ['squad_secret' => 'Red']]),
        $tools->call($run, 'propose_child_issue', ['title' => 'c', 'type' => 'Secret Kind', 'custom_fields' => ['severity' => 'S1']]),
        $tools->call($run, 'propose_child_issue', ['title' => 'c', 'type' => 'Bug', 'custom_fields' => ['design_link' => 'javascript:alert(1)']]),
        $tools->call($run, 'propose_child_issue', ['title' => 'c', 'custom_fields' => ['Squad Secret' => 'Red']]),
    ];
    foreach ($results as $r) {
        // "Secret Kind" / "Squad Secret" may be echoed as the unknown input; nothing else of theirs (their option, their archived field) is listed.
        expect($r)->toHaveKey('error')->and(json_encode($r))->not->toContain('Red')->not->toContain('Their Archived')->not->toContain('theirs');
    }
    expect($run->changes()->count())->toBe(0);
});

test('CSV mapping: one field twice in any spelling, or one column to two targets (built-in included), is refused', function () {
    $this->actingAs($this->pat);
    $csv = "Title,A,B\nRow,S1,https://x.example\n";
    $this->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)])->assertSessionHasNoErrors();
    $preview = fn (array $m) => $this->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import/preview'), ['mapping' => $m]);

    $preview(['title' => 0, 'field:severity' => 1, 'field:SEVERITY' => 2])->assertSessionHasErrors('mapping.field:SEVERITY');
    $preview(['title' => 0, 'field:Severity' => 1, 'field:severity' => 2])->assertSessionHasErrors('mapping.field:severity');
    $preview(['title' => 1, 'field:severity' => 1])->assertSessionHasErrors('mapping.field:severity');
    $preview(['title' => 0, 'description' => '1', 'field:severity' => 1])->assertSessionHasErrors('mapping.field:severity');
    $preview(['title' => 0, 'field:severity' => null, 'field:Severity' => 1, 'description' => null])->assertSessionHasNoErrors();
    // Another workspace's field by key is unknown here, not a second mapping.
    $preview(['title' => 0, "field:{$this->theirField->key}" => 1])->assertSessionHasErrors("mapping.field:{$this->theirField->key}");
});

test('CR2: another workspace\'s archived fields are neither counted nor named in the total-cap refusal', function () {
    config(['pm.custom_fields_total_cap' => 2]);
    $fields = app(CustomFieldService::class);
    $fields->create($this->ws, $this->ann, ['name' => 'Mine One', 'type' => 'number']);
    $fields->create($this->ws, $this->ann, ['name' => 'Mine Two', 'type' => 'number']);
    $fields->archive(field($this->ws, 'mine_two'), $this->ann);

    try {
        $fields->create($this->ws, $this->ann, ['name' => 'Mine Three', 'type' => 'number']);
        $this->fail('created over the total cap');
    } catch (ValidationException $e) {
        expect(json_encode($e->errors()))->toContain('Mine Two')->not->toContain('Their Archived')->not->toContain('Mine One');
    }
    // Their own count is separate: Eve still has room for one more (1 live + 1 archived = 2 would be the cap, so she is at it).
    expect(fn () => $fields->create($this->theirs, $this->eve, ['name' => 'Third', 'type' => 'number']))->toThrow(ValidationException::class);
});

test('a Viewer patching a field id that is not in this workspace (or missing) with a junk body gets 403/404, not a 422 describing the form', function () {
    $this->actingAs($this->vic);
    foreach ([$this->theirField->id, 999999] as $id) {
        expect($this->patchJson(w("/settings/fields/{$id}"), ['name' => str_repeat('x', 99)])->status())->toBeIn([403, 404]);
    }
});

test('links: an international host is accepted whatever its letters (uppercase, Cyrillic, CJK), not only ones parse_url leaves intact', function () {
    apiAs($this->ann);
    // parse_url() replaces bytes it takes for control characters (0x80-0x9F in this locale) with "_", so these hosts are mangled and refused.
    foreach (['HTTPS://BÜCHER.example', 'https://пример.рф/', 'https://例え.jp/', 'https://ÉCOLE.fr/'] as $good) {
        $key = $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'type' => 'bug', 'custom_fields' => ['design_link' => $good]])->assertCreated()->json('data.key');
        expect($this->getJson("/api/v1/issues/{$key}")->json('data.custom_fields.design_link'))->toBe($good);
    }
});

test('a restore (Undo) is not held to the 50-ref cap that user input is', function () {
    $issue = makeIssue($this->web, $this->ann, ['title' => 'x', 'type' => 'bug']);
    $refs = array_fill_keys(array_map(fn ($i) => "f{$i}", range(1, 51)), null);
    $messages = function (bool $restoring) use ($issue, $refs) {
        try {
            app(FieldValueService::class)->resolve($this->web, $this->bugType, $refs, $issue, restoring: $restoring);
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->implode(' ');
        }

        return '';
    };

    expect($messages(false))->toBe('At most 50 fields per request.')->and($messages(true))->not->toContain('At most 50');
});

test('a proposed child whose type has a required field is refused now even with no custom_fields', function () {
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'subtask')->sole(), $this->ann, [['field' => 'business_value', 'required' => true]]);
    [$agent] = makeAgent($this->ann, AgentLevel::Write, name: 'Helper');
    aiReady($this->ws);
    $bug = makeIssue($this->web, $this->ann, ['title' => 'Login fails', 'type' => 'bug']);
    $run = app(AgentRunService::class)->start($this->ann, $agent, $bug, null, 'Triage.');

    expect(app(RunTools::class)->call($run, 'propose_child_issue', ['title' => 'x'])['error'])->toBe('Business value is required for Sub-task.')
        ->and($run->changes()->count())->toBe(0);
});
