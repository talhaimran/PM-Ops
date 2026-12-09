<?php

use App\Models\User;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\VersionService;

// 8-R8: bulk add/remove of fix and affects versions, previewed, applied per issue, undone as one batch.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $svc = app(VersionService::class);
    $svc->create($this->web, $this->ann, ['name' => '1.0']);
    $svc->create($this->web, $this->ann, ['name' => '1.1']);
    $this->old = $svc->create($this->web, $this->ann, ['name' => '0.9']);
    $svc->create($this->ops, $this->ann, ['name' => '9.9']);
    $this->names = fn (string $key, string $rel = 'fixVersions') => app(IssueService::class)->resolve($this->ann, $key)->{$rel}->pluck('name')->all();
});

function vbulk(string $action, array $data, User $as): array
{
    test()->flushSession();
    $response = test()->actingAs($as)->from(w('/search'))->post(w("/bulk-edit/{$action}"), $data);

    return [$response, session('bulk')];
}

test('add and remove: preview, apply, no-op detection and a batch Undo', function () {
    makeIssue($this->web, $this->ann, ['fix_versions' => ['1.0']]);                       // WEB-1
    makeIssue($this->web, $this->ann, ['fix_versions' => ['1.0', '1.1'], 'affects_versions' => ['0.9']]); // WEB-2
    makeIssue($this->web, $this->ann);                                                    // WEB-3
    $keys = ['WEB-1', 'WEB-2', 'WEB-3'];

    [, $bulk] = vbulk('preview', ['keys' => $keys, 'changes' => ['fix_versions_add' => ['1.1']]], $this->ann);
    expect(collect($bulk['preview']['items'])->pluck('key')->all())->toEqualCanonicalizing(['WEB-1', 'WEB-3'])
        ->and($bulk['preview']['unchanged'])->toBe(['WEB-2']);

    vbulk('apply', ['items' => $bulk['preview']['items'], 'changes' => ['fix_versions_add' => ['1.1']]], $this->ann);
    $undo = session('undo');
    expect(($this->names)('WEB-1'))->toBe(['1.0', '1.1'])->and(($this->names)('WEB-3'))->toBe(['1.1'])
        ->and($undo['message'])->toBe('Changed fix versions on 2 issues');

    $this->flushSession();
    $this->actingAs($this->ann)->from(w('/search'))->post($undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect(($this->names)('WEB-1'))->toBe(['1.0'])->and(($this->names)('WEB-3'))->toBe([]);

    [, $bulk] = vbulk('preview', ['keys' => $keys, 'changes' => ['affects_versions_remove' => ['0.9']]], $this->ann);
    vbulk('apply', ['items' => $bulk['preview']['items'], 'changes' => ['affects_versions_remove' => ['0.9']]], $this->ann);
    expect(collect($bulk['preview']['items'])->pluck('key')->all())->toBe(['WEB-2'])
        ->and(($this->names)('WEB-2', 'affectsVersions'))->toBe([]);
});

test('an archived or unknown name skips the issue with the project\'s valid list; nothing is written', function () {
    app(VersionService::class)->update($this->old, $this->ann, ['status' => 'archived']);
    makeIssue($this->web, $this->ann);

    [, $bulk] = vbulk('preview', ['keys' => ['WEB-1'], 'changes' => ['fix_versions_add' => ['0.9']]], $this->ann);
    expect($bulk['preview']['items'])->toBe([])
        ->and($bulk['preview']['skipped'][0]['reason'])->toBe('0.9 is archived. Versions you can use: 1.0, 1.1.');

    [, $bulk] = vbulk('preview', ['keys' => ['WEB-1'], 'changes' => ['affects_versions_add' => ['4.4']]], $this->ann);
    expect($bulk['preview']['skipped'][0]['reason'])->toBe('Unknown versions: 4.4; versions in WEB: 1.0, 1.1.');

    [, $bulk] = vbulk('apply', ['items' => [['key' => 'WEB-1', 'version' => 1]], 'changes' => ['fix_versions_add' => ['0.9']]], $this->ann);
    expect($bulk['result']['applied'])->toBe([])->and(($this->names)('WEB-1'))->toBe([]);
});

test('a version name from another project is refused for an issue in this one, per project in a mixed selection', function () {
    makeIssue($this->web, $this->ann);
    makeIssue($this->ops, $this->ann);

    [, $bulk] = vbulk('preview', ['keys' => ['WEB-1', 'OPS-1'], 'changes' => ['fix_versions_add' => ['9.9']]], $this->ann);
    expect(collect($bulk['preview']['items'])->pluck('key')->all())->toBe(['OPS-1'])
        ->and($bulk['preview']['skipped'][0]['key'])->toBe('WEB-1')
        ->and($bulk['preview']['skipped'][0]['reason'])->toStartWith('Unknown versions: 9.9; versions in WEB:');

    vbulk('apply', ['items' => $bulk['preview']['items'], 'changes' => ['fix_versions_add' => ['9.9']]], $this->ann);
    expect(($this->names)('WEB-1'))->toBe([])->and(($this->names)('OPS-1'))->toBe(['9.9']);
});

test('"all matching" selects by a version filter', function () {
    makeIssue($this->web, $this->ann, ['fix_versions' => ['1.0']]);
    makeIssue($this->web, $this->ann);

    [, $bulk] = vbulk('preview', ['all' => true, 'filter' => ['fix_version' => 'none'], 'changes' => ['affects_versions_add' => ['1.1']]], $this->ann);
    expect(collect($bulk['preview']['items'])->pluck('key')->all())->toBe(['WEB-2']);
});

test('the request rejects an unlisted change and non-string names', function () {
    makeIssue($this->web, $this->ann);
    vbulk('preview', ['keys' => ['WEB-1'], 'changes' => ['fix_versions_add' => [['x']]]], $this->ann)[0]->assertSessionHasErrors('changes.fix_versions_add.0');
    vbulk('preview', ['keys' => ['WEB-1'], 'changes' => ['versions_add' => ['1.0']]], $this->ann)[0]->assertSessionHasErrors('changes');
});

test('an issue that already holds a version archived later is unchanged for that add; others are still refused', function () {
    makeIssue($this->web, $this->ann, ['fix_versions' => ['0.9']]);
    makeIssue($this->web, $this->ann);
    app(VersionService::class)->update($this->old, $this->ann, ['status' => 'archived']);

    [, $bulk] = vbulk('preview', ['keys' => ['WEB-1', 'WEB-2'], 'changes' => ['fix_versions_add' => ['0.9']]], $this->ann);
    expect($bulk['preview']['unchanged'])->toBe(['WEB-1'])
        ->and($bulk['preview']['items'])->toBe([])
        ->and($bulk['preview']['skipped'])->toBe([['key' => 'WEB-2', 'reason' => '0.9 is archived. Versions you can use: 1.0, 1.1.']]);
});

test('an archived version can be bulk-removed, and Undo puts it back', function () {
    makeIssue($this->web, $this->ann, ['fix_versions' => ['0.9', '1.0']]);
    makeIssue($this->web, $this->ann, ['fix_versions' => ['0.9']]);
    app(VersionService::class)->update($this->old, $this->ann, ['status' => 'archived']);
    expect(app(FilterService::class)->options($this->ann, $this->web))->toMatchArray(['archived_versions' => ['0.9']])
        ->and(app(FilterService::class)->options($this->ann, $this->web)['versions'])->not->toContain('0.9');
    $changes = ['fix_versions_remove' => ['0.9']];

    [, $bulk] = vbulk('preview', ['keys' => ['WEB-1', 'WEB-2'], 'changes' => $changes], $this->ann);
    expect(collect($bulk['preview']['items'])->pluck('key')->all())->toEqualCanonicalizing(['WEB-1', 'WEB-2']);

    vbulk('apply', ['items' => $bulk['preview']['items'], 'changes' => $changes], $this->ann);
    $undo = session('undo');
    expect(($this->names)('WEB-1'))->toBe(['1.0'])->and(($this->names)('WEB-2'))->toBe([]);

    $this->flushSession();
    $this->actingAs($this->ann)->from(w('/search'))->post($undo['url'], $undo['data'])->assertSessionHasNoErrors();
    expect(($this->names)('WEB-1'))->toBe(['0.9', '1.0'])->and(($this->names)('WEB-2'))->toBe(['0.9']);
});
