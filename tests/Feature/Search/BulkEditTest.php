<?php

use App\Enums\ProjectRole;
use App\Events\ProjectChanged;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\Activity;
use App\Models\InboxItem;
use App\Models\Issue;
use App\Models\Label;
use App\Models\User;
use App\Services\BulkEditService;
use App\Services\ColumnService;
use App\Services\CurrentWorkspace;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\SprintService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

// 4-R15 to 4-R18, Review Focus 1: web bulk edit, previewed, applied per issue, undone as one batch.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->bob = User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    addMember($this->web, $this->bob, ProjectRole::Member);
    // A project ann can only view: zed made it.
    $this->zed = User::factory()->create(['email' => 'zed@example.com']);
    $this->doc = makeProject($this->zed, 'DOC');
    addMember($this->doc, $this->ann, ProjectRole::Viewer);
    // "Review" (In Progress category) is on WEB's board only.
    app(ColumnService::class)->create($this->web, $this->ann, ['name' => 'Review']);
    $this->issue = fn (string $key) => app(IssueService::class)->resolve($this->ann, $key)->load('status', 'labels');
});

/** POST a bulk route as $user from the Search page; returns [response, flashed bulk payload]. */
function bulk(string $action, array $data, User $as): array
{
    test()->flushSession();
    $response = test()->actingAs($as)->from(w('/search'))->post(w("/bulk-edit/{$action}"), $data);

    return [$response, session('bulk')];
}

test('Review Focus 1: mixed issues preview, apply with confirm, then a batch Undo that skips what changed', function () {
    foreach (['One', 'Two', 'Three', 'Four', 'Blocker'] as $title) {
        makeIssue($this->web, $this->ann, ['title' => $title]);
    }
    makeIssue($this->ops, $this->ann, ['title' => 'Ops']);
    makeIssue($this->doc, $this->zed, ['title' => 'Doc']);
    app(LinkService::class)->link(($this->issue)('WEB-5'), 'blocks', ($this->issue)('WEB-4'), $this->ann);
    $keys = ['WEB-1', 'WEB-2', 'WEB-3', 'WEB-4', 'OPS-1', 'DOC-1'];
    $changes = ['status' => 'Review'];

    [$response, $bulk] = bulk('preview', ['keys' => $keys, 'changes' => $changes], $this->ann);
    $response->assertRedirect(w('/search'))->assertSessionHasNoErrors();
    $preview = $bulk['preview'];
    expect(collect($preview['items'])->pluck('key')->all())->toEqualCanonicalizing(['WEB-1', 'WEB-2', 'WEB-3', 'WEB-4'])
        ->and(collect($preview['skipped'])->pluck('reason', 'key')->all())->toEqual([
            'OPS-1' => 'OPS has no status "Review".',
            'DOC-1' => "You can't edit DOC-1.",
        ])
        ->and($preview['warned'])->toEqual([['key' => 'WEB-4', 'code' => 'confirm', 'message' => "WEB-4 is blocked by WEB-5 (To Do), which isn't resolved."]]);

    // Edited after the preview.
    app(IssueService::class)->update(($this->issue)('WEB-1'), $this->bob, ['title' => 'Edited by Bob']);

    // Without confirm the warned one is named and nothing is saved (2-D4).
    [$response] = bulk('apply', ['items' => $preview['items'], 'changes' => $changes], $this->ann);
    $response->assertSessionHasErrors(['confirm' => "WEB-4 is blocked by WEB-5 (To Do), which isn't resolved."]);
    expect(Issue::whereHas('status', fn ($q) => $q->where('name', 'Review'))->count())->toBe(0);

    [$response, $bulk] = bulk('apply', ['items' => $preview['items'], 'changes' => $changes, 'confirm' => true], $this->ann);
    $response->assertSessionHasNoErrors();
    expect($bulk['result']['applied'])->toEqualCanonicalizing(['WEB-2', 'WEB-3', 'WEB-4'])
        ->and($bulk['result']['skipped'])->toEqual([['key' => 'WEB-1', 'reason' => 'WEB-1 changed since you selected it.']])
        ->and(($this->issue)('WEB-1')->status->name)->toBe('To Do')
        ->and(($this->issue)('WEB-2')->status->name)->toBe('Review')
        ->and(($this->issue)('WEB-4')->status->name)->toBe('Review');
    $undo = session('undo');
    expect($undo['message'])->toBe('Changed status on 3 issues')
        ->and($undo['url'])->toEndWith(w('/bulk-edit/undo'));

    // Edited after the bulk change: Undo leaves it and names it.
    app(IssueService::class)->update(($this->issue)('WEB-3'), $this->bob, ['priority' => 'high']);
    $this->flushSession();
    $this->actingAs($this->ann)->from(w('/search'))->post($undo['url'], $undo['data'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('warning', "Undid 2 of 3. WEB-3 changed since, so it wasn't undone.");
    expect(($this->issue)('WEB-2')->status->name)->toBe('To Do')
        ->and(($this->issue)('WEB-4')->status->name)->toBe('To Do')
        ->and(($this->issue)('WEB-3')->status->name)->toBe('Review');
});

test('more than the cap is refused with the 4-D2 text, by keys and by "all matching"', function () {
    expect(BulkEditService::tooMany())->toBe('Bulk edit works on up to 500 issues. Narrow the filters.');
    config(['pm.bulk_limit' => 2]);
    foreach (['One', 'Two', 'Three'] as $title) {
        makeIssue($this->web, $this->ann, ['title' => $title]);
    }

    bulk('preview', ['all' => true, 'filter' => [], 'changes' => ['priority' => 'high']], $this->ann)[0]
        ->assertSessionHasErrors(['bulk' => 'Bulk edit works on up to 2 issues. Narrow the filters.']);
    bulk('preview', ['keys' => ['WEB-1', 'WEB-2', 'WEB-3'], 'changes' => ['priority' => 'high']], $this->ann)[0]
        ->assertSessionHasErrors('keys');
    bulk('apply', ['items' => [['key' => 'WEB-1', 'version' => 1], ['key' => 'WEB-2', 'version' => 1], ['key' => 'WEB-3', 'version' => 1]], 'changes' => ['priority' => 'high']], $this->ann)[0]
        ->assertSessionHasErrors('items');
});

test('"all N matching" never includes hidden or deleted issues, and the count matches', function () {
    $mia = addMember($this->web, User::factory()->create(['email' => 'mia@example.com']), ProjectRole::Member);
    asWorkspaceMember($mia);
    makeIssue($this->web, $this->ann, ['title' => 'Bug one', 'type' => 'bug']);
    makeIssue($this->web, $this->ann, ['title' => 'Bug two', 'type' => 'bug']);
    makeIssue($this->web, $this->ann, ['title' => 'Task', 'type' => 'task']);
    makeIssue($this->web, $this->ann, ['title' => 'Deleted bug', 'type' => 'bug']);
    makeIssue($this->ops, $this->ann, ['title' => 'Hidden bug', 'type' => 'bug']);
    app(IssueService::class)->delete(($this->issue)('WEB-4'), $this->ann);

    [$response, $bulk] = bulk('preview', ['all' => true, 'filter' => ['type' => ['bug']], 'changes' => ['priority' => 'high']], $mia);

    $response->assertSessionHasNoErrors();
    expect(collect($bulk['preview']['items'])->pluck('key')->all())->toEqualCanonicalizing(['WEB-1', 'WEB-2'])
        ->and($bulk['preview']['skipped'])->toBe([])
        ->and(json_encode($bulk))->not->toContain('OPS');
    // A hidden or deleted key sent by hand is dropped, not listed.
    $bulk = bulk('preview', ['keys' => ['WEB-1', 'WEB-4', 'OPS-1', 'NOPE-9'], 'changes' => ['priority' => 'high']], $mia)[1];
    expect($bulk['preview'])->toEqual(['items' => [['key' => 'WEB-1', 'version' => 1]], 'skipped' => [], 'unchanged' => [], 'warned' => []]);
});

test('labels are added and removed, never replaced', function () {
    foreach (['frontend', 'backend', 'urgent'] as $name) {
        Label::create(['project_id' => $this->web->id, 'name' => $name, 'color' => '#000000']);
    }
    makeIssue($this->web, $this->ann, ['labels' => ['frontend', 'backend']]);
    makeIssue($this->web, $this->ann, ['labels' => ['backend']]);
    $service = app(BulkEditService::class);
    $changes = ['labels_add' => ['urgent'], 'labels_remove' => ['backend']];

    $preview = $service->preview($this->ann, ['keys' => ['WEB-1', 'WEB-2']], $changes);
    $result = $service->apply($this->ann, $preview['items'], $changes, false);

    expect($result['applied'])->toEqualCanonicalizing(['WEB-1', 'WEB-2'])
        ->and(($this->issue)('WEB-1')->labels->pluck('name')->sort()->values()->all())->toBe(['frontend', 'urgent'])
        ->and(($this->issue)('WEB-2')->labels->pluck('name')->all())->toBe(['urgent']);

    // Undo puts each issue's own labels back.
    $service->undo($this->ann, $result['undo']);
    expect(($this->issue)('WEB-1')->labels->pluck('name')->sort()->values()->all())->toBe(['backend', 'frontend'])
        ->and(($this->issue)('WEB-2')->labels->pluck('name')->all())->toBe(['backend']);
});

test('a label or sprint the project lacks skips its issues up front', function () {
    Label::create(['project_id' => $this->web->id, 'name' => 'urgent', 'color' => '#000000']);
    app(SprintService::class)->create($this->web, ['name' => 'Sprint 1']);
    makeIssue($this->web, $this->ann);
    makeIssue($this->ops, $this->ann);

    $service = app(BulkEditService::class);
    expect($service->preview($this->ann, ['keys' => ['WEB-1', 'OPS-1']], ['labels_add' => ['urgent']])['skipped'])
        ->toEqual([['key' => 'OPS-1', 'reason' => 'OPS has no label "urgent".']])
        ->and($service->preview($this->ann, ['keys' => ['WEB-1', 'OPS-1']], ['sprint' => 'Sprint 1'])['skipped'])
        ->toEqual([['key' => 'OPS-1', 'reason' => 'OPS has no open sprint "Sprint 1".']]);
});

test('delete is soft and Undo restores it', function () {
    makeIssue($this->web, $this->ann, ['title' => 'One']);
    makeIssue($this->web, $this->ann, ['title' => 'Two']);

    [$response, $bulk] = bulk('apply', ['items' => [['key' => 'WEB-1', 'version' => 1], ['key' => 'WEB-2', 'version' => 1]], 'changes' => ['delete' => true]], $this->ann);

    $response->assertSessionHasNoErrors();
    expect($bulk['result']['applied'])->toEqualCanonicalizing(['WEB-1', 'WEB-2'])
        ->and(Issue::count())->toBe(0)
        ->and(Issue::onlyTrashed()->count())->toBe(2);
    $undo = session('undo');
    // I2: an opaque token, not the keys and data.
    expect($undo['message'])->toBe('Deleted 2 issues')->and(array_keys($undo['data']))->toBe(['token'])
        ->and($undo['data']['token'])->not->toContain('WEB-');

    $this->flushSession();
    $this->actingAs($this->ann)->post($undo['url'], $undo['data'])->assertSessionHasNoErrors()->assertSessionMissing('warning');
    expect(Issue::count())->toBe(2);
});

test('a multi-field change writes one activity row and one inbox row per recipient per issue', function () {
    makeIssue($this->web, $this->bob, ['title' => 'One']);
    makeIssue($this->web, $this->bob, ['title' => 'Two']);
    $before = Activity::count();

    $service = app(BulkEditService::class);
    $changes = ['status' => 'In Progress', 'assignee' => 'bob@example.com', 'priority' => 'high'];
    $service->apply($this->ann, $service->preview($this->ann, ['keys' => ['WEB-1', 'WEB-2']], $changes)['items'], $changes, false);

    expect(Activity::count() - $before)->toBe(2)
        ->and(InboxItem::where('user_id', $this->bob->id)->count())->toBe(2)
        ->and(InboxItem::where('user_id', $this->bob->id)->pluck('issue_id')->unique())->toHaveCount(2)
        // Never the actor.
        ->and(InboxItem::where('user_id', $this->ann->id)->count())->toBe(0);
});

test('broadcasts go out once per project', function () {
    config(['broadcasting.default' => 'reverb']);
    Event::fake([ProjectChanged::class]);
    foreach (range(1, 3) as $i) {
        makeIssue($this->web, $this->ann);
    }
    makeIssue($this->ops, $this->ann);
    Event::fake([ProjectChanged::class]);

    $service = app(BulkEditService::class);
    $result = $service->apply($this->ann, $service->preview($this->ann, ['keys' => ['WEB-1', 'WEB-2', 'WEB-3', 'OPS-1']], ['priority' => 'high'])['items'], ['priority' => 'high'], false);

    expect($result['applied'])->toHaveCount(4);
    $sent = Event::dispatched(ProjectChanged::class)->map(fn ($args) => $args[0]->projectId)->values()->all();
    expect($sent)->toEqualCanonicalizing([$this->web->id, $this->ops->id]);

    Event::fake([ProjectChanged::class]);
    $service->undo($this->ann, $result['undo']);
    expect(Event::dispatched(ProjectChanged::class))->toHaveCount(2);
});

test('a Viewer-only selection previews as all skipped and applies nothing', function () {
    makeIssue($this->doc, $this->zed, ['title' => 'One']);
    makeIssue($this->doc, $this->zed, ['title' => 'Two']);

    [, $bulk] = bulk('preview', ['keys' => ['DOC-1', 'DOC-2'], 'changes' => ['priority' => 'high']], $this->ann);
    expect($bulk['preview']['items'])->toBe([])
        ->and(collect($bulk['preview']['skipped'])->pluck('key')->all())->toEqualCanonicalizing(['DOC-1', 'DOC-2']);

    [$response, $bulk] = bulk('apply', ['items' => [['key' => 'DOC-1', 'version' => 1], ['key' => 'DOC-2', 'version' => 1]], 'changes' => ['priority' => 'high']], $this->ann);
    $response->assertSessionHasNoErrors();
    expect($bulk['result']['applied'])->toBe([])
        ->and(session('undo'))->toBeNull()
        ->and(Issue::where('priority', 'high')->count())->toBe(0);

    // Nor delete, nor undo data sent by hand.
    bulk('apply', ['items' => [['key' => 'DOC-1', 'version' => 1]], 'changes' => ['delete' => true]], $this->ann);
    $this->actingAs($this->ann)->post(w('/bulk-edit/undo'), ['token' => 'not-a-token']);
    expect(Issue::count())->toBe(2)->and(Issue::where('priority', 'high')->count())->toBe(0);
});

test('changes are validated: one field at least, delete alone, known priorities', function () {
    makeIssue($this->web, $this->ann);

    bulk('preview', ['keys' => ['WEB-1'], 'changes' => []], $this->ann)[0]->assertSessionHasErrors('changes');
    bulk('preview', ['keys' => ['WEB-1'], 'changes' => ['delete' => true, 'priority' => 'high']], $this->ann)[0]->assertSessionHasErrors('changes.delete');
    bulk('preview', ['keys' => ['WEB-1'], 'changes' => ['priority' => 'nope']], $this->ann)[0]->assertSessionHasErrors('changes.priority');
    bulk('preview', ['keys' => ['WEB-1'], 'changes' => ['title' => 'x']], $this->ann)[0]->assertSessionHasErrors('changes');
});

test('I2: Undo takes only the token apply made, for the person and workspace it was made for', function () {
    makeIssue($this->web, $this->ann, ['title' => 'One']);
    $service = app(BulkEditService::class);
    $token = $service->apply($this->ann, [['key' => 'WEB-1', 'version' => 1]], ['priority' => 'high'], false)['undo'];

    // A hand-made payload is not a token.
    $this->actingAs($this->ann)->from(w('/search'))->post(w('/bulk-edit/undo'), ['items' => [['key' => 'WEB-1', 'version' => 2, 'data' => ['priority' => 'lowest']]]])
        ->assertSessionHasErrors('token');
    $this->actingAs($this->ann)->from(w('/search'))->post(w('/bulk-edit/undo'), ['token' => 'forged'])
        ->assertSessionHasErrors(['undo' => "This Undo can't be used any more."]);
    // A token made for another workspace.
    $this->actingAs($this->ann)->from(w('/search'))->post(w('/bulk-edit/undo'), ['token' => encrypt([...decrypt($token), 'workspace_id' => 999999])])
        ->assertSessionHasErrors(['undo' => "This Undo can't be used any more."]);
    // Another person's token.
    $this->actingAs($this->bob)->from(w('/search'))->post(w('/bulk-edit/undo'), ['token' => $token])
        ->assertSessionHasErrors(['undo' => "This Undo can't be used any more."]);
    expect(($this->issue)('WEB-1')->priority->value)->toBe('high');

    $this->actingAs($this->ann)->from(w('/search'))->post(w('/bulk-edit/undo'), ['token' => $token])->assertSessionHasNoErrors();
    expect(($this->issue)('WEB-1')->priority->value)->not->toBe('high');
});

test('I1 and M1: deleting a parent with its sub-task (parent first) gives each its own entry, and Undo brings both back cleanly', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Parent']);
    makeIssue($this->web, $this->ann, ['title' => 'Child', 'parent' => 'WEB-1']);
    $service = app(BulkEditService::class);

    $result = $service->apply($this->ann, [['key' => 'WEB-1', 'version' => 1], ['key' => 'WEB-2', 'version' => 1]], ['delete' => true], false);
    expect($result['applied'])->toEqualCanonicalizing(['WEB-1', 'WEB-2'])->and($result['skipped'])->toBe([])
        ->and(Issue::count())->toBe(0);

    expect($service->undo($this->ann, $result['undo']))->toEqual(['applied' => ['WEB-1', 'WEB-2'], 'skipped' => []])
        ->and(Issue::count())->toBe(2);
});

test('I1: a restore that finds its issue live counts as done, and a hidden one still reads as changed', function () {
    $mia = addMember($this->web, User::factory()->create(['email' => 'mia@example.com']), ProjectRole::Member);
    addMember($this->ops, $mia, ProjectRole::Member);
    asWorkspaceMember($mia);
    makeIssue($this->web, $this->ann, ['title' => 'Parent']);
    makeIssue($this->web, $this->ann, ['title' => 'Child', 'parent' => 'WEB-1']);
    makeIssue($this->ops, $this->ann, ['title' => 'Ops']);
    $service = app(BulkEditService::class);
    $token = $service->apply($mia, [['key' => 'WEB-1', 'version' => 1], ['key' => 'WEB-2', 'version' => 1], ['key' => 'OPS-1', 'version' => 1]], ['delete' => true], false)['undo'];
    // Someone restored the parent meanwhile, and OPS went out of mia's sight.
    app(IssueService::class)->restore(app(IssueService::class)->resolveDeleted($this->ann, 'WEB-1'), $this->ann);
    $this->ops->members()->detach($mia->id);

    $undo = $service->undo($mia->fresh(), $token);

    expect($undo['applied'])->toEqualCanonicalizing(['WEB-1', 'WEB-2'])
        ->and($undo['skipped'])->toEqual([['key' => 'OPS-1', 'reason' => "OPS-1 changed since, so it wasn't undone."]])
        ->and(Issue::where('project_id', $this->web->id)->count())->toBe(2);
});

test('M2: adding a label past 20 skips that issue', function () {
    $names = collect(range(1, 21))->map(fn ($i) => "l{$i}");
    $names->each(fn ($n) => Label::create(['project_id' => $this->web->id, 'name' => $n, 'color' => '#000000']));
    makeIssue($this->web, $this->ann, ['labels' => $names->take(20)->all()]);
    makeIssue($this->web, $this->ann);

    $result = app(BulkEditService::class)->apply($this->ann, [['key' => 'WEB-1', 'version' => 1], ['key' => 'WEB-2', 'version' => 1]], ['labels_add' => ['l21']], false);

    expect($result['applied'])->toBe(['WEB-2'])
        ->and($result['skipped'])->toEqual([['key' => 'WEB-1', 'reason' => 'WEB-1 would have more than 20 labels.']]);
});

test('M3: Undo counts items and restores together against the cap', function () {
    config(['pm.bulk_limit' => 2]);
    foreach (['One', 'Two', 'Three'] as $title) {
        makeIssue($this->web, $this->ann, ['title' => $title]);
    }
    $service = app(BulkEditService::class);
    $edit = $service->apply($this->ann, [['key' => 'WEB-1', 'version' => 1], ['key' => 'WEB-2', 'version' => 1]], ['priority' => 'high'], false)['undo'];
    $payload = decrypt($edit);
    $token = encrypt([...$payload, 'restore' => [['key' => 'WEB-3', 'activity_id' => 1]]]);

    expect(fn () => $service->undo($this->ann, $token))->toThrow(ValidationException::class, BulkEditService::tooMany());
});

test('M6: a hidden key and a missing key read the same, in apply and in Undo', function () {
    $mia = addMember($this->web, User::factory()->create(['email' => 'mia@example.com']), ProjectRole::Member);
    addMember($this->ops, $mia, ProjectRole::Member);
    asWorkspaceMember($mia);
    makeIssue($this->web, $this->ann);
    makeIssue($this->web, $this->ann);
    makeIssue($this->ops, $this->ann);
    $service = app(BulkEditService::class);
    $same = fn (array $r) => collect($r['skipped'])->map(fn ($s) => str_replace($s['key'], 'KEY', $s['reason']))->all();

    // Undo first: mia edits WEB-2 and OPS-1, then OPS goes out of sight and WEB-2 is deleted.
    $token = $service->apply($mia, [['key' => 'WEB-2', 'version' => 1], ['key' => 'OPS-1', 'version' => 1]], ['priority' => 'high'], false)['undo'];
    $this->ops->members()->detach($mia->id);
    app(IssueService::class)->delete(($this->issue)('WEB-2'), $this->ann);
    $undo = $service->undo($mia->fresh(), $token);
    expect($undo['applied'])->toBe([])->and($same($undo))->toBe(['KEY changed since, so it wasn\'t undone.', 'KEY changed since, so it wasn\'t undone.']);

    $hidden = $service->apply($mia->fresh(), [['key' => 'WEB-1', 'version' => 1], ['key' => 'OPS-1', 'version' => 2]], ['priority' => 'high'], false);
    $missing = $service->apply($mia->fresh(), [['key' => 'WEB-1', 'version' => 2], ['key' => 'OPS-9', 'version' => 2]], ['priority' => 'low'], false);
    expect(count($hidden['applied']))->toBe(count($missing['applied']))
        ->and($same($hidden))->toBe($same($missing))
        ->and($same($hidden))->toBe(['KEY was not found.']);
});

test('M7: without confirm, the 2-D4 check names only issues still at their previewed version', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Blocked, stale']);
    makeIssue($this->web, $this->ann, ['title' => 'Blocker']);
    app(LinkService::class)->link(($this->issue)('WEB-2'), 'blocks', ($this->issue)('WEB-1'), $this->ann);
    $version = ($this->issue)('WEB-1')->version;
    app(IssueService::class)->update(($this->issue)('WEB-1'), $this->bob, ['title' => 'Edited']);

    $result = app(BulkEditService::class)->apply($this->ann, [['key' => 'WEB-1', 'version' => $version]], ['status' => 'Review'], false);

    expect($result['skipped'])->toEqual([['key' => 'WEB-1', 'reason' => 'WEB-1 changed since you selected it.']]);
});

test('the 11th bulk apply or undo in a minute is refused, apart from the export limit', function () {
    foreach (range(1, 5) as $i) {
        $this->actingAs($this->ann)->post(w('/bulk-edit/apply'))->assertRedirect();
        $this->actingAs($this->ann)->post(w('/bulk-edit/undo'))->assertRedirect();
    }

    $this->actingAs($this->ann)->post(w('/bulk-edit/apply'))->assertStatus(429);
    $this->actingAs($this->ann)->post(w('/bulk-edit/undo'))->assertStatus(429);
    $this->actingAs($this->ann)->get(w('/issues/export.csv'))->assertOk();
});

test('PR 61: a delete Undo restores only the deletion it made, not a later one in the same second', function () {
    makeIssue($this->web, $this->ann, ['title' => 'One']);
    $service = app(BulkEditService::class);
    $issues = app(IssueService::class);
    $this->freezeSecond();
    $token = $service->apply($this->ann, [['key' => 'WEB-1', 'version' => 1]], ['delete' => true], false)['undo'];
    expect($service->undo($this->ann, $token)['applied'])->toBe(['WEB-1']);
    // Deleted again within the same (frozen) second, so deleted_at alone can't tell the two deletions apart.
    $issues->delete($issues->resolve($this->ann, 'WEB-1'), $this->bob);

    $replay = $service->undo($this->ann, $token);

    expect($replay['applied'])->toBe([])
        ->and($replay['skipped'])->toEqual([['key' => 'WEB-1', 'reason' => "WEB-1 changed since, so it wasn't undone."]])
        ->and(Issue::count())->toBe(0);
});

test('PR 61: issues that already have the values are reported as unchanged, in preview and apply', function () {
    Label::create(['project_id' => $this->web->id, 'name' => 'ui', 'color' => '#000000']);
    makeIssue($this->web, $this->ann, ['priority' => 'high', 'labels' => ['ui']]);
    makeIssue($this->web, $this->ann, ['priority' => 'low']);
    makeIssue($this->web, $this->ann, ['priority' => 'high', 'labels' => ['ui'], 'assignee' => 'bob@example.com']);
    $changes = ['priority' => 'high', 'labels_add' => ['UI']];
    $service = app(BulkEditService::class);

    $preview = $service->preview($this->ann, ['keys' => ['WEB-1', 'WEB-2', 'WEB-3']], $changes);
    expect(collect($preview['items'])->pluck('key')->all())->toBe(['WEB-2'])
        ->and($preview['unchanged'])->toEqualCanonicalizing(['WEB-1', 'WEB-3'])
        ->and($service->preview($this->ann, ['keys' => ['WEB-3']], ['assignee' => 'BOB@example.com', 'sprint' => null, 'estimate' => null])['unchanged'])->toBe(['WEB-3']);

    // Already set by the time of apply (previewed before someone else set it).
    [$response, $bulk] = bulk('apply', ['items' => [['key' => 'WEB-1', 'version' => 1], ['key' => 'WEB-2', 'version' => 1]], 'changes' => $changes], $this->ann);

    $response->assertSessionHasNoErrors();
    expect($bulk['result']['applied'])->toBe(['WEB-2'])
        ->and($bulk['result']['unchanged'])->toBe(['WEB-1'])
        ->and(session('undo')['message'])->toBe('Changed 1 issue');
});

test('final review: a non-canonical key is a validation error, never a 500', function () {
    makeIssue($this->web, $this->ann);

    bulk('apply', ['items' => [['key' => 'WEB-01', 'version' => 1]], 'changes' => ['priority' => 'high']], $this->ann)[0]->assertSessionHasErrors('items.0.key');
    bulk('preview', ['keys' => ['WEB-01'], 'changes' => ['priority' => 'high']], $this->ann)[0]->assertSessionHasErrors('keys.0');
    expect(($this->issue)('WEB-1')->priority->value)->not->toBe('high');
});

test('final review: assignee, sprint, estimate and a Done status apply together, and Undo takes each back', function () {
    makeIssue($this->web, $this->ann, ['title' => 'One']);
    makeIssue($this->web, $this->ann, ['title' => 'Two']);
    app(SprintService::class)->create($this->web, ['name' => 'Sprint 1']);
    $service = app(BulkEditService::class);
    $changes = ['assignee' => 'bob@example.com', 'sprint' => 'Sprint 1', 'estimate' => 5, 'status' => 'Done'];

    $result = $service->apply($this->ann, $service->preview($this->ann, ['keys' => ['WEB-1', 'WEB-2']], $changes)['items'], $changes, true);

    expect($result['applied'])->toEqualCanonicalizing(['WEB-1', 'WEB-2']);
    foreach (['WEB-1', 'WEB-2'] as $key) {
        $i = ($this->issue)($key);
        expect($i->assignee_id)->toBe($this->bob->id)->and($i->sprint_id)->not->toBeNull()->and($i->story_points)->toBe(5)
            ->and($i->status->name)->toBe('Done')->and($i->resolution->value)->toBe('done')->and($i->resolved_at)->not->toBeNull();
    }

    $service->undo($this->ann, $result['undo']);
    foreach (['WEB-1', 'WEB-2'] as $key) {
        $i = ($this->issue)($key);
        expect($i->assignee_id)->toBeNull()->and($i->sprint_id)->toBeNull()->and($i->story_points)->toBeNull()
            ->and($i->status->name)->toBe('To Do')->and($i->resolution)->toBeNull()->and($i->resolved_at)->toBeNull();
    }
});

test('final review: replaying an edit Undo applies nothing, names the keys, and keeps a later edit', function () {
    makeIssue($this->web, $this->ann, ['title' => 'One']);
    makeIssue($this->web, $this->ann, ['title' => 'Two']);
    $service = app(BulkEditService::class);
    $token = $service->apply($this->ann, [['key' => 'WEB-1', 'version' => 1], ['key' => 'WEB-2', 'version' => 1]], ['priority' => 'high'], false)['undo'];
    expect($service->undo($this->ann, $token)['applied'])->toEqualCanonicalizing(['WEB-1', 'WEB-2']);
    app(IssueService::class)->update(($this->issue)('WEB-1'), $this->bob, ['priority' => 'low']);

    $replay = $service->undo($this->ann, $token);

    expect($replay['applied'])->toBe([])
        ->and(collect($replay['skipped'])->pluck('reason', 'key')->all())->toEqual([
            'WEB-1' => "WEB-1 changed since, so it wasn't undone.",
            'WEB-2' => "WEB-2 changed since, so it wasn't undone.",
        ])
        ->and(($this->issue)('WEB-1')->priority->value)->toBe('low');
});

// Step 11 cleanup D1: a refusal partway through keeps the refusal visible and an Undo for exactly what was applied.
test('a suspension or archive landing partway keeps an Undo for the applied issues only', function (string $refusedBy, array $changes) {
    foreach (['One', 'Two', 'Three'] as $title) {
        makeIssue($this->web, $this->ann, ['title' => $title]);
    }
    [$table, $column, $message] = $refusedBy === 'suspension'
        ? ['workspaces', 'suspended_at', EnsureWorkspaceWritable::MESSAGES['suspended']]
        : ['projects', 'archived_at', 'WEB is archived. Restore it to make changes.'];
    $id = $table === 'workspaces' ? $this->web->workspace_id : $this->web->id;
    // Lands with the first issue's write, so every later one is refused under its locks.
    $armed = true;
    Event::listen('eloquent.created: '.Activity::class, function () use (&$armed, $table, $column, $id) {
        if ($armed) {
            $armed = false;
            DB::table($table)->where('id', $id)->update([$column => now()]);
        }
    });
    $state = fn () => Issue::withTrashed()->orderBy('number')->get()->map(fn (Issue $i) => [$i->priority->value, $i->trashed()])->all();
    $before = $state();
    $items = array_map(fn ($n) => ['key' => "WEB-{$n}", 'version' => 1], [1, 2, 3]);

    [$response, $bulk] = bulk('apply', ['items' => $items, 'changes' => $changes], $this->ann);
    $response->assertRedirect(w('/search'))->assertSessionHas('warning', $message);
    expect($bulk['result']['applied'])->toBe(['WEB-1'])
        ->and(collect($bulk['result']['skipped'])->all())->toBe([['key' => 'WEB-2', 'reason' => $message], ['key' => 'WEB-3', 'reason' => $message]]);
    $after = $state();
    expect($after[0])->not->toBe($before[0])->and(array_slice($after, 1))->toBe(array_slice($before, 1));
    $token = session('undo')['data']['token'];

    // Refused while it lasts, and nothing changes.
    [$response] = bulk('undo', ['token' => $token], $this->ann);
    $response->assertSessionHas('warning');
    expect($state())->toBe($after);

    DB::table($table)->where('id', $id)->update([$column => null]);
    app()->forgetInstance(CurrentWorkspace::class);
    [$response] = bulk('undo', ['token' => $token], $this->ann);
    $response->assertSessionMissing('warning');
    expect($state())->toBe($before);
})->with([
    'suspension, update' => ['suspension', ['priority' => 'high']],
    'suspension, delete' => ['suspension', ['delete' => true]],
    'archive, update' => ['archive', ['priority' => 'high']],
    'archive, delete' => ['archive', ['delete' => true]],
]);
