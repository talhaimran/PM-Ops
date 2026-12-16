<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\ProjectService;
use App\Services\VersionService;
use Inertia\Testing\AssertableInertia as Assert;

// 10-R6, 10-R16: the report pages show the service's numbers; sprints off hides the sprint reports.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
});

test('the burndown page carries the report, the reports on offer and the sprints', function () {
    reportSprintFixture($this->web, $this->ann);

    $this->actingAs($this->ann)->get(w('/projects/WEB/reports/burndown?sprint=S1'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Projects/Reports')
        ->where('report', 'burndown')
        ->where('available', ['burndown', 'sprint', 'velocity', 'burnup', 'cumulative_flow', 'cycle_time'])
        ->where('error', null)
        ->where('data.unit', 'points')
        ->where('data.rows.0', ['at' => '2026-12-01T10:00:00+00:00', 'remaining' => 10, 'ideal' => 10])
        ->where('sprints', ['S1'])
        ->where('params.sprint', 'S1'));
});

test('the bare reports URL opens the first report on offer', function () {
    $this->actingAs($this->ann)->get(w('/projects/WEB/reports'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('report', 'burndown'));
});

test('no started sprint and no completed sprint are empty states, not errors', function () {
    $this->actingAs($this->ann)->get(w('/projects/WEB/reports/burndown'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('data', null)->where('error', 'WEB has no started sprint yet. Start a sprint to see this report.'));
    $this->actingAs($this->ann)->get(w('/projects/WEB/reports/velocity'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('data.rows', [])->where('error', null));
});

test('sprints off: only the Kanban reports are offered and a sprint report says why', function () {
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false]);

    $this->actingAs($this->ann)->get(w('/projects/WEB/reports'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('available', ['burnup', 'cumulative_flow', 'cycle_time'])->where('report', 'burnup'));
    $this->actingAs($this->ann)->get(w('/projects/WEB/reports/velocity'))->assertNotFound();
});

test('an unknown report is a 404 and bad parameters are refused', function () {
    $this->actingAs($this->ann)->get(w('/projects/WEB/reports/nope'))->assertNotFound();
    $this->actingAs($this->ann)->get(w('/projects/WEB/reports/cycle_time?from=yesterday'))->assertSessionHasErrors('from');
});

test('a viewer may read; someone outside the project may not', function () {
    $viewer = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);
    $this->actingAs($viewer)->get(w('/projects/WEB/reports/cycle_time'))->assertOk();

    $outsider = User::factory()->create();
    joinWorkspace($outsider, 'acme');
    $this->actingAs($outsider)->get(w('/projects/WEB/reports/cycle_time'))->assertForbidden();
});

test('the release page carries the version\'s burnup, the same numbers as the report', function () {
    $v = app(VersionService::class)->create($this->web, $this->ann, ['name' => '1.0']);
    makeIssue($this->web, $this->ann, ['story_points' => 3, 'fix_versions' => ['1.0']]);

    $this->actingAs($this->ann)->get(w("/projects/WEB/versions/{$v->id}"))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('burnup.report', 'burnup')->where('burnup.meta.version', '1.0')->where('burnup.rows', fn ($rows) => collect($rows)->last()['scope'] === 3));
});

test('unknown report, version, sprint and sprints-off sprint reports are 404 on the page and the CSV', function () {
    reportSprintFixture($this->web, $this->ann);
    foreach (['nope', 'nope.csv', 'burnup?version=9.9', 'burnup.csv?version=9.9', 'burndown?sprint=Nope', 'burndown.csv?sprint=Nope'] as $path) {
        $this->actingAs($this->ann)->get(w("/projects/WEB/reports/{$path}"))->assertNotFound();
    }
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false]);
    foreach (['burndown', 'burndown.csv', 'velocity.csv'] as $path) {
        $this->actingAs($this->ann)->get(w("/projects/WEB/reports/{$path}"))->assertNotFound();
    }
});

test('the page offers filter options for this project and viewer, and a filter narrows the rows', function () {
    $this->actingAs($this->ann)->get(w('/projects/WEB/reports/cumulative_flow'))->assertInertia(fn (Assert $p) => $p
        ->where('filter_options.members.0.email', $this->ann->email)
        ->has('filter_options.types')->has('filter_options.priorities')->has('filter_options.labels'));

    $this->web->labels()->create(['name' => 'ui', 'color' => '#6b7280']);
    makeIssue($this->web, $this->ann, ['title' => 'Hot', 'priority' => 'high', 'labels' => ['ui']]);
    makeIssue($this->web, $this->ann, ['title' => 'Cold', 'priority' => 'low']);
    $total = fn ($response) => collect($response->viewData('page')['props']['data']['rows'])->last();
    $count = fn (array $row) => array_sum(array_filter($row, 'is_int'));
    $day = now()->toDateString();
    $q = "from={$day}&to={$day}&measure=count";

    expect($count($total($this->actingAs($this->ann)->get(w("/projects/WEB/reports/cumulative_flow?{$q}")))))->toBe(2)
        ->and($count($total($this->actingAs($this->ann)->get(w("/projects/WEB/reports/cumulative_flow?{$q}&priority=high")))))->toBe(1)
        ->and($count($total($this->actingAs($this->ann)->get(w("/projects/WEB/reports/cumulative_flow?{$q}&labels[]=ui")))))->toBe(1);
});

test('the release page burnup spans the version itself: start date to release date', function () {
    $this->travelTo('2026-06-01 10:00:00');
    $v = app(VersionService::class)->create($this->web, $this->ann, ['name' => '0.5', 'start_date' => '2026-06-01', 'release_date' => '2026-06-20']);
    makeIssue($this->web, $this->ann, ['story_points' => 2, 'fix_versions' => ['0.5']]);
    $this->travelTo('2026-12-15 10:00:00');

    $this->actingAs($this->ann)->get(w("/projects/WEB/versions/{$v->id}"))->assertInertia(fn (Assert $p) => $p
        ->where('burnup.from', '2026-06-01T00:00:00+00:00')->where('burnup.to', '2026-06-20T23:59:59+00:00')
        ->where('burnup.rows.0.scope', 0));

    // No dates: from the first scope event; unreleased: to today.
    $w = app(VersionService::class)->create($this->web, $this->ann, ['name' => '0.6']);
    $this->actingAs($this->ann)->get(w("/projects/WEB/versions/{$w->id}"))->assertInertia(fn (Assert $p) => $p
        ->where('burnup.from', fn ($f) => str_starts_with($f, '2026-12-15')));
});

test('a Free workspace: the release page of a version released long ago still renders, empty and history limited', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::HistoryDays, '90', 'override');
    $this->travelTo('2026-05-01 10:00:00');
    $v = app(VersionService::class)->create($this->web, $this->ann, ['name' => '0.1', 'start_date' => '2026-04-01', 'release_date' => '2026-05-20']);
    makeIssue($this->web, $this->ann, ['story_points' => 2, 'fix_versions' => ['0.1']]);
    $this->travelTo('2026-12-15 10:00:00');

    $this->actingAs($this->ann)->get(w("/projects/WEB/versions/{$v->id}"))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('burnup.meta.history_limited', true)->where('burnup.rows', []));
});

test('the release page, the full report and REST give one series for a version', function () {
    $this->travelTo('2026-06-01 10:00:00');
    $v = app(VersionService::class)->create($this->web, $this->ann, ['name' => '0.5', 'start_date' => '2026-06-01', 'release_date' => '2026-06-10']);
    makeIssue($this->web, $this->ann, ['story_points' => 2, 'fix_versions' => ['0.5']]);
    $this->travelTo('2026-12-15 10:00:00');

    $release = $this->actingAs($this->ann)->get(w("/projects/WEB/versions/{$v->id}"))->viewData('page')['props']['burnup'];
    $page = $this->actingAs($this->ann)->get(w('/projects/WEB/reports/burnup?version=0.5'))->viewData('page')['props']['data'];
    apiAs($this->ann);
    $rest = $this->getJson('/api/v1/projects/WEB/reports/burnup?version=0.5')->assertOk()->json('data');

    expect($release['series'])->toEqual($page['series'])->and($rest['series'])->toEqual($page['series'])->and($rest['from'])->toBe('2026-06-01T00:00:00+00:00');
});
