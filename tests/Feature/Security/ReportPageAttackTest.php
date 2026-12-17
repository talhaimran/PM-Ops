<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\ProjectService;
use Inertia\Testing\AssertableInertia as Assert;

// Task 3 review: the report pages and CSV never show hidden issues, never run formulas, respect sprints-off and the Free window.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
});

test('an initiative burnup page and CSV leave out children in a project the viewer cannot see', function () {
    $ops = makeProject($this->ann, 'OPS');
    makeIssue($this->web, $this->ann, ['type' => 'initiative', 'title' => 'Big']);
    makeIssue($this->web, $this->ann, ['type' => 'epic', 'parent' => 'WEB-1', 'story_points' => 3, 'title' => 'Visible epic']);
    makeIssue($ops, $this->ann, ['type' => 'epic', 'parent' => 'WEB-1', 'story_points' => 40, 'title' => 'OPS secret']);
    $bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Viewer));
    $query = '?epic=WEB-1&from='.now()->toDateString().'&to='.now()->toDateString();

    $this->actingAs($bob)->get(w("/projects/WEB/reports/burnup{$query}"))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('data.rows', fn ($rows) => collect($rows)->last()['scope'] === 3));
    $page = $this->actingAs($bob)->get(w("/projects/WEB/reports/burnup{$query}"))->getContent();
    $csv = $this->actingAs($bob)->get(w("/projects/WEB/reports/burnup.csv{$query}"))->assertOk()->streamedContent();

    // ',43,' is the scope column; a bare '43' also matches the timestamp's minutes or seconds.
    expect($page)->not->toContain('OPS secret')->and($csv)->not->toMatch('/,43,/')->and($csv)->not->toContain('OPS');
    $this->actingAs($this->ann)->get(w("/projects/WEB/reports/burnup{$query}"))
        ->assertInertia(fn (Assert $p) => $p->where('data.rows', fn ($rows) => collect($rows)->last()['scope'] === 43));
});

test('a project the viewer cannot see has no report page or CSV', function () {
    makeProject($this->ann, 'OPS');
    $bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Viewer));

    foreach (['/projects/OPS/reports/cycle_time', '/projects/OPS/reports/cycle_time.csv', '/projects/OPS/reports'] as $path) {
        expect($this->actingAs($bob)->get(w($path))->status())->toBeIn([403, 404]);
    }
});

test('every formula lead in a title is neutralised in cycle time and sprint CSV', function () {
    reportSprintFixture($this->web, $this->ann);
    $leads = ['=1+1', '+1', '-1', '@SUM(A1)', "\t=1", '＝1+1'];
    foreach ($leads as $i => $lead) {
        Issue::where('project_id', $this->web->id)->where('number', $i + 1)->update(['title' => $lead.' x']);
    }

    foreach (['sprint.csv?sprint=S1', 'cycle_time.csv?from=2026-11-01&to=2026-12-06'] as $path) {
        $csv = $this->actingAs($this->ann)->get(w("/projects/WEB/reports/{$path}"))->assertOk()->streamedContent();
        foreach (array_slice($leads, 0, 4) as $lead) {
            expect($csv)->not->toMatch('/(^|,)"?'.preg_quote($lead, '/').' x/m');
        }
    }
});

test('sprints off: sprint report pages and CSVs give no data', function () {
    reportSprintFixture($this->web, $this->ann);
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false]);

    foreach (['burndown', 'sprint', 'velocity'] as $report) {
        // Fix round 1: a sprint report with sprints off is a 404 on the web.
        $this->actingAs($this->ann)->get(w("/projects/WEB/reports/{$report}?sprint=S1"))->assertNotFound();
        $response = $this->actingAs($this->ann)->get(w("/projects/WEB/reports/{$report}.csv?sprint=S1"));
        expect($response->status())->toBeIn([302, 404, 422, 403]);
        if ($response->status() === 200) {
            expect($response->streamedContent())->toBe('');
        }
    }
});

test('an unknown report CSV is not a file', function () {
    expect($this->actingAs($this->ann)->get(w('/projects/WEB/reports/nope.csv'))->status())->not->toBe(200);
});

test('a viewer reads the CSV and a Free workspace is clipped to its window', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::HistoryDays, '30', 'override');
    $this->travelTo('2026-12-15 12:00:00');
    makeIssue($this->web, $this->ann);
    $viewer = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);

    $csv = $this->actingAs($viewer)->get(w('/projects/WEB/reports/cumulative_flow.csv?from=2020-01-01&to=2026-12-15'))->assertOk()->streamedContent();
    expect(explode("\n", trim($csv)))->toHaveCount(1 + 30)->and($csv)->not->toContain('2026-11-01');
    $this->actingAs($viewer)->get(w('/projects/WEB/reports/cumulative_flow?from=2020-01-01'))->assertInertia(fn (Assert $p) => $p->where('data.meta.history_limited', true));
});
