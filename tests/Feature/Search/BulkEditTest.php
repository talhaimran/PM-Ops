<?php

use App\Enums\ProjectRole;
use App\Events\ProjectChanged;
use App\Models\Activity;
use App\Models\InboxItem;
use App\Models\Issue;
use App\Models\Label;
use App\Models\User;
use App\Services\BulkEditService;
use App\Services\ColumnService;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\SprintService;
use Illuminate\Support\Facades\Event;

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
        ->and($preview['warned'])->toEqual([['key' => 'WEB-4', 'message' => "WEB-4 is blocked by WEB-5 (To Do), which isn't resolved."]]);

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
    expect($bulk['preview'])->toEqual(['items' => [['key' => 'WEB-1', 'version' => 1]], 'skipped' => [], 'warned' => []]);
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
    expect($undo['message'])->toBe('Deleted 2 issues')->and($undo['data']['restore'])->toEqualCanonicalizing(['WEB-1', 'WEB-2']);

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
    $this->actingAs($this->ann)->post(w('/bulk-edit/undo'), ['items' => [['key' => 'DOC-1', 'version' => 1, 'data' => ['priority' => 'high']]]]);
    expect(Issue::count())->toBe(2)->and(Issue::where('priority', 'high')->count())->toBe(0);
});

test('changes are validated: one field at least, delete alone, known priorities', function () {
    makeIssue($this->web, $this->ann);

    bulk('preview', ['keys' => ['WEB-1'], 'changes' => []], $this->ann)[0]->assertSessionHasErrors('changes');
    bulk('preview', ['keys' => ['WEB-1'], 'changes' => ['delete' => true, 'priority' => 'high']], $this->ann)[0]->assertSessionHasErrors('changes.delete');
    bulk('preview', ['keys' => ['WEB-1'], 'changes' => ['priority' => 'nope']], $this->ann)[0]->assertSessionHasErrors('changes.priority');
    bulk('preview', ['keys' => ['WEB-1'], 'changes' => ['title' => 'x']], $this->ann)[0]->assertSessionHasErrors('changes');
});
