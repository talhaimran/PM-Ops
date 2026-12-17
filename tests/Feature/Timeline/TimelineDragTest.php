<?php

use App\Enums\ProjectRole;
use App\Models\Activity;
use App\Models\Issue;
use App\Models\User;
use App\Services\IssueService;
use App\Services\LinkService;

// 10-R12, spec 7.5: a timeline drag is an ordinary web issue update (start_date, due_date, version): the date-shift
// choice, conflicts and Undo work as on the issue page.

beforeEach(function () {
    $this->ann = User::factory()->create();
    makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    makeIssue($this->web, $this->ann, ['title' => 'First', 'type' => 'epic', 'start_date' => '2026-12-01', 'due_date' => '2026-12-10']); // WEB-1
    makeIssue($this->web, $this->ann, ['title' => 'Second', 'type' => 'epic', 'start_date' => '2026-12-11', 'due_date' => '2026-12-15']); // WEB-2
    $issues = app(IssueService::class);
    app(LinkService::class)->link($issues->resolve($this->ann, 'WEB-1'), 'precedes', $issues->resolve($this->ann, 'WEB-2'), $this->ann);
    $this->dates = function (int $n) {
        $i = Issue::where('project_id', $this->web->id)->where('number', $n)->sole();

        return [$i->start_date?->format('Y-m-d'), $i->due_date?->format('Y-m-d'), $i->version];
    };
    $this->actingAs($this->ann);
});

test('ask: dragging a predecessor saves its dates, proposes the shift and moves nothing else', function () {
    $this->patch(w('/issues/WEB-1'), ['version' => 1, 'start_date' => '2026-12-04', 'due_date' => '2026-12-13'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('dateShift', fn ($s) => $s['key'] === 'WEB-1' && $s['shifts'] === [['key' => 'WEB-2', 'start_date' => '2026-12-13', 'due_date' => '2026-12-17', 'note' => null]]);

    expect(($this->dates)(1))->toBe(['2026-12-04', '2026-12-13', 2])->and(($this->dates)(2))->toBe(['2026-12-11', '2026-12-15', 1]);
});

test('always: the successor shifts through IssueService::update, with its version bumped and the reason in its activity', function () {
    $this->ann->forceFill(['date_shift' => 'always'])->save();

    $this->patch(w('/issues/WEB-1'), ['version' => 1, 'start_date' => '2026-12-04', 'due_date' => '2026-12-13'])->assertSessionHasNoErrors()->assertSessionMissing('dateShift');

    expect(($this->dates)(2))->toBe(['2026-12-13', '2026-12-17', 2]);
    $entry = Activity::where('issue_id', Issue::where('number', 2)->value('id'))->latest('id')->first();
    expect($entry->changes['shifted_by'])->toEqual(['from' => null, 'to' => 'WEB-1']);
});

test('a stale version is a conflict and changes nothing', function () {
    app(IssueService::class)->update(app(IssueService::class)->resolve($this->ann, 'WEB-1'), $this->ann, ['title' => 'Renamed']);

    $this->patchJson(w('/issues/WEB-1'), ['version' => 1, 'due_date' => '2026-12-13'])->assertStatus(409)->assertJsonPath('current_version', 2);
    $this->patch(w('/issues/WEB-1'), ['version' => 1, 'due_date' => '2026-12-13'])->assertSessionHas('conflict', fn ($c) => $c['key'] === 'WEB-1');

    expect(($this->dates)(1))->toBe(['2026-12-01', '2026-12-10', 2]);
});

test('a Viewer\'s drag is refused', function () {
    $vic = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);

    $this->actingAs($vic)->patch(w('/issues/WEB-1'), ['version' => 1, 'due_date' => '2026-12-13'])->assertForbidden();

    expect(($this->dates)(1))->toBe(['2026-12-01', '2026-12-10', 1]);
});

test('Undo puts both dates back', function () {
    $this->ann->forceFill(['date_shift' => 'never'])->save();
    $this->patch(w('/issues/WEB-1'), ['version' => 1, 'start_date' => '2026-12-04', 'due_date' => '2026-12-13'])->assertSessionHasNoErrors();
    $undo = session('undo');
    expect($undo['message'])->toBe('WEB-1 updated');

    $this->{$undo['method']}($undo['url'], $undo['data'])->assertSessionHasNoErrors();

    expect(array_slice(($this->dates)(1), 0, 2))->toBe(['2026-12-01', '2026-12-10']);
});
