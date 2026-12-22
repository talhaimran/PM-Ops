<?php

use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\BulkEditService;
use App\Services\FieldValueService;
use App\Services\IssueService;
use App\Services\IssueTypeService;

// Step 11 PR 4 (11-R16): bulk edit sets or clears one field per action; issues whose type lacks it are skipped; one Undo.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']), ProjectRole::Member);
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, [['field' => 'severity'], ['field' => 'browser_device'], ['field' => 'reviewer']]);
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'custom_fields' => ['severity' => 'S2', 'browser_device' => ['Chrome']]]);
    makeIssue($this->web, $this->ann, ['type' => 'bug']);
    makeIssue($this->web, $this->ann, ['type' => 'task']);
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'custom_fields' => ['severity' => 'S1']]);
    $this->values = fn (string $key) => app(FieldValueService::class)->present(app(IssueService::class)->resolve($this->ann, $key));
    $this->bulk = function (string $action, array $data) {
        $this->flushSession();
        $response = $this->actingAs($this->ann)->from(w('/search'))->post(w("/bulk-edit/{$action}"), $data);

        return [$response, session('bulk'), session('undo')];
    };
});

test('Set: previewed with skip reasons and unchanged issues, applied through IssueService with versions, then one Undo', function () {
    $changes = ['custom_fields' => ['severity' => 'S1']];
    [$response, $bulk] = ($this->bulk)('preview', ['keys' => ['WEB-1', 'WEB-2', 'WEB-3', 'WEB-4'], 'changes' => $changes]);
    $response->assertSessionHasNoErrors();
    $preview = $bulk['preview'];
    // Newest first, as the list sorts.
    expect(collect($preview['items'])->pluck('key')->all())->toBe(['WEB-2', 'WEB-1'])
        ->and($preview['skipped'])->toBe([['key' => 'WEB-3', 'reason' => 'Task has no Severity']])
        ->and($preview['unchanged'])->toBe(['WEB-4']);

    [$response, $bulk, $undo] = ($this->bulk)('apply', ['items' => $preview['items'], 'changes' => $changes]);
    $response->assertSessionHasNoErrors();
    expect($bulk['result']['applied'])->toBe(['WEB-2', 'WEB-1'])
        ->and(($this->values)('WEB-1'))->toBe(['severity' => 'S1', 'browser_device' => ['Chrome']])
        ->and(($this->values)('WEB-2'))->toBe(['severity' => 'S1'])
        ->and(app(IssueService::class)->resolve($this->ann, 'WEB-1')->version)->toBe(2)
        ->and($undo['message'])->toBe('Changed Severity on 2 issues');

    $this->actingAs($this->ann)->from(w('/search'))->post($undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect(($this->values)('WEB-1'))->toBe(['severity' => 'S2', 'browser_device' => ['Chrome']])
        ->and(($this->values)('WEB-2'))->toBe([]);
});

test('Clear, and a multi-select Set replaces the list', function () {
    [, $bulk] = ($this->bulk)('preview', ['keys' => ['WEB-1', 'WEB-2'], 'changes' => ['custom_fields' => ['severity' => null]]]);
    expect(collect($bulk['preview']['items'])->pluck('key')->all())->toBe(['WEB-1'])->and($bulk['preview']['unchanged'])->toBe(['WEB-2']);
    ($this->bulk)('apply', ['items' => $bulk['preview']['items'], 'changes' => ['custom_fields' => ['severity' => null]]]);
    expect(($this->values)('WEB-1'))->toBe(['browser_device' => ['Chrome']]);

    [, $bulk] = ($this->bulk)('preview', ['keys' => ['WEB-1'], 'changes' => ['custom_fields' => ['browser_device' => ['Safari', 'Edge']]]]);
    ($this->bulk)('apply', ['items' => $bulk['preview']['items'], 'changes' => ['custom_fields' => ['browser_device' => ['Safari', 'Edge']]]]);
    expect(($this->values)('WEB-1'))->toBe(['browser_device' => ['Safari', 'Edge']]);
});

test('one field per action; an unknown field, an archived one or a bad value is refused up front or per issue', function () {
    ($this->bulk)('preview', ['keys' => ['WEB-1'], 'changes' => ['custom_fields' => ['severity' => 'S1', 'browser_device' => []]]])[0]
        ->assertSessionHasErrors(['changes.custom_fields' => 'Bulk edit sets or clears one field at a time.']);
    ($this->bulk)('preview', ['keys' => ['WEB-1'], 'changes' => ['custom_fields' => ['nope' => 'x']]])[0]
        ->assertSessionHasErrors(['custom_fields']);
    [, $bulk] = ($this->bulk)('preview', ['keys' => ['WEB-1', 'WEB-2'], 'changes' => ['custom_fields' => ['severity' => 'S9']]]);
    expect($bulk['preview']['skipped'])->toBe([
        ['key' => 'WEB-2', 'reason' => 'Severity has no option "S9". Options: S1, S2, S3, S4.'],
        ['key' => 'WEB-1', 'reason' => 'Severity has no option "S9". Options: S1, S2, S3, S4.'],
    ]);
    [, $bulk] = ($this->bulk)('preview', ['keys' => ['WEB-1'], 'changes' => ['custom_fields' => ['reviewer' => 'zed@example.com']]]);
    expect($bulk['preview']['skipped'][0]['reason'])->toStartWith('zed@example.com is not a member of WEB.');
});

test('two bulk previews on one service with different fields share no state', function () {
    $service = app(BulkEditService::class);
    $keys = ['keys' => ['WEB-1', 'WEB-2', 'WEB-3', 'WEB-4']];
    $this->actingAs($this->ann);
    $a = $service->preview($this->ann, $keys, ['custom_fields' => ['severity' => 'S1']]);
    $b = $service->preview($this->ann, $keys, ['custom_fields' => ['browser_device' => ['Chrome']]]);
    $again = $service->preview($this->ann, $keys, ['custom_fields' => ['severity' => 'S1']]);

    expect($a['skipped'])->toBe([['key' => 'WEB-3', 'reason' => 'Task has no Severity']])
        ->and($b['skipped'])->toBe([['key' => 'WEB-3', 'reason' => 'Task has no Browser / device']])
        ->and($b['unchanged'])->toBe(['WEB-1'])
        ->and($again)->toEqual($a);
});
