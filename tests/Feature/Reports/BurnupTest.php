<?php

use App\Enums\ProjectRole;
use App\Models\IssueScopeEvent;
use App\Models\User;
use App\Services\IssueService;
use App\Services\ReportService;
use App\Services\VersionService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

// 10-R5, 10-R19 burnup: scope from issue_scope_events, today's members as the baseline before an issue's first event.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    $this->issues = app(IssueService::class);
    $this->at = fn (string $time) => $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
    $this->edit = fn (int $n, array $data) => $this->issues->update($this->issues->resolve($this->ann, "WEB-{$n}"), $this->ann, $data);
    $this->report = fn (array $params, ?User $as = null) => app(ReportService::class)->report($this->web->refresh(), $as ?? $this->ann, 'burnup', $params);
    $this->ys = fn (array $r, string $key) => collect(collect($r['series'])->firstWhere('key', $key)['points'])->pluck('y')->all();

    ($this->at)('2026-11-01 10:00:00');
    app(VersionService::class)->create($this->web, $this->ann, ['name' => '1.0']);
    $one = makeIssue($this->web, $this->ann, ['story_points' => 3, 'fix_versions' => ['1.0']]); // WEB-1: a member from before deploy
    IssueScopeEvent::where('issue_id', $one->id)->delete();
    makeIssue($this->web, $this->ann, ['story_points' => 5]);                          // WEB-2: joins mid-range
    makeIssue($this->web, $this->ann, ['story_points' => 2, 'fix_versions' => ['1.0']]); // WEB-3: leaves
    makeIssue($this->web, $this->ann, ['story_points' => 1]);                          // WEB-4: joins, leaves, rejoins
    ($this->at)('2026-12-02 10:00:00');
    ($this->edit)(4, ['fix_versions' => ['1.0']]);
    ($this->at)('2026-12-03 10:00:00');
    ($this->edit)(2, ['fix_versions' => ['1.0']]);
    ($this->edit)(4, ['fix_versions' => []]);
    ($this->at)('2026-12-03 12:00:00');
    ($this->edit)(1, ['status' => 'Done']);
    ($this->at)('2026-12-04 10:00:00');
    ($this->edit)(3, ['fix_versions' => []]);
    ($this->at)('2026-12-04 12:00:00');
    ($this->edit)(4, ['fix_versions' => ['1.0']]);
    ($this->at)('2026-12-06 10:00:00');
});

test('scope steps up when an issue joins, down when one leaves; completed follows resolution Done', function () {
    $r = ($this->report)(['version' => '1.0', 'from' => '2026-12-01', 'to' => '2026-12-05']);

    expect(collect(collect($r['series'])->firstWhere('key', 'scope')['points'])->pluck('x')->all())->toBe([
        '2026-12-01T00:00:00+00:00', '2026-12-02T00:00:00+00:00', '2026-12-03T00:00:00+00:00', '2026-12-04T00:00:00+00:00', '2026-12-05T00:00:00+00:00', '2026-12-05T23:59:59+00:00',
    ])->and(($this->ys)($r, 'scope'))->toEqual([5, 5, 6, 10, 9, 9])
        ->and(($this->ys)($r, 'completed'))->toEqual([0, 0, 0, 3, 3, 3])
        ->and($r['rows'][3])->toEqual(['at' => '2026-12-04T00:00:00+00:00', 'scope' => 10, 'completed' => 3])
        ->and($r['meta'])->toMatchArray(['approximate_before' => null, 'version' => '1.0', 'history_limited' => false]);

    expect(($this->ys)(($this->report)(['version' => '1.0', 'from' => '2026-12-01', 'to' => '2026-12-05', 'measure' => 'count']), 'scope'))->toEqual([2, 2, 3, 3, 3, 3]);
});

test('with no scope events at all, today\'s members are the scope from their creation; approximate_before is null', function () {
    IssueScopeEvent::query()->delete();

    $r = ($this->report)(['version' => '1.0', 'from' => '2026-12-01', 'to' => '2026-12-05']);
    expect(($this->ys)($r, 'scope'))->toEqual([9, 9, 9, 9, 9, 9])->and($r['meta']['approximate_before'])->toBeNull();
});

test('a version whose issues have no scope events still says scope before the table\'s first event is approximate', function () {
    app(VersionService::class)->create($this->web, $this->ann, ['name' => '2.0']);
    $five = makeIssue($this->web, $this->ann, ['story_points' => 4, 'fix_versions' => ['2.0']]);
    IssueScopeEvent::where('issue_id', $five->id)->delete();

    $r = ($this->report)(['version' => '2.0', 'from' => '2026-12-05', 'to' => '2026-12-06']);
    expect($r['meta']['approximate_before'])->toBeNull()->and(($this->ys)($r, 'scope'))->toEqual([0, 0, 4]);
});

test('approximate_before shows only when the range starts before the table\'s first scope event', function () {
    expect(($this->report)(['version' => '1.0', 'from' => '2026-10-31', 'to' => '2026-11-02'])['meta']['approximate_before'])->toBe('2026-11-01T10:00:00+00:00')
        ->and(($this->report)(['version' => '1.0', 'from' => '2026-11-01', 'to' => '2026-11-02'])['meta']['approximate_before'])->toBe('2026-11-01T10:00:00+00:00')
        ->and(($this->report)(['version' => '1.0', 'from' => '2026-11-02', 'to' => '2026-11-03'])['meta']['approximate_before'])->toBeNull();
});

test('a version\'s default range is its own span: creation (no dates, no events) to now', function () {
    $r = ($this->report)(['version' => '1.0']);
    expect($r['from'])->toBe('2026-11-01T00:00:00+00:00')->and($r['to'])->toBe('2026-12-06T10:00:00+00:00');
});

test('an initiative\'s burnup counts only the children the viewer can see', function () {
    $ops = makeProject($this->ann, 'OPS');
    makeIssue($this->web, $this->ann, ['type' => 'initiative', 'title' => 'Big']);                         // WEB-5
    makeIssue($this->web, $this->ann, ['type' => 'epic', 'parent' => 'WEB-5', 'story_points' => 3]);       // WEB-6
    makeIssue($ops, $this->ann, ['type' => 'epic', 'parent' => 'WEB-5', 'story_points' => 4, 'title' => 'OPS secret']); // OPS-1
    $bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Viewer));

    $params = ['epic' => 'WEB-5', 'from' => '2026-12-06', 'to' => '2026-12-06'];
    expect(($this->ys)(($this->report)($params), 'scope'))->toEqual([0, 7]);
    $forBob = ($this->report)($params, $bob);
    expect(($this->ys)($forBob, 'scope'))->toEqual([0, 3])->and(json_encode($forBob))->not->toContain('OPS');
});

test('a version or an epic is required; a Story is refused; an unknown version is a 404 listing the versions', function () {
    $reports = app(ReportService::class);
    $error = fn (array $params) => rescue(fn () => $reports->report($this->web, $this->ann, 'burnup', $params), fn (ValidationException $e) => [$e->status, $e->errors()], false);

    expect($error([]))->toBe([422, ['version' => ['Name a version or an epic for the burnup.']]])
        ->and($error(['epic' => 'WEB-1']))->toBe([422, ['epic' => ['WEB-1 is a Task. Burnup works for epics and initiatives.']]])
        ->and($error(['version' => '9.9']))->toBe([404, ['version' => ['Version "9.9" was not found in WEB. Versions: 1.0.']]]);
});
