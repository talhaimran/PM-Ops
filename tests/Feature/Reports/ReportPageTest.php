<?php

use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\ProjectService;
use App\Services\VersionService;
use Inertia\Testing\AssertableInertia as Assert;

// 10-R6, 10-R16: the report pages show the service's numbers; sprints off hides the sprint reports.

beforeEach(function () {
    $this->ann = User::factory()->create();
    makeWorkspace($this->ann, 'acme');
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
    $this->actingAs($this->ann)->get(w('/projects/WEB/reports/velocity'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('data', null)->where('error', 'WEB has sprints turned off.'));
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
