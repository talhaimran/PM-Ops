<?php

use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\GetBoard;
use App\Mcp\Tools\SearchIssues;
use App\Models\User;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

// 10-R9: Done clearing is a read filter on the board only (web, REST, MCP get_board); search, lists and reports keep the issues.

/** The board's Done column (last) as the web page gets it. */
function doneColumn(User $as): array
{
    $board = null;
    test()->actingAs($as)->get(w('/projects/WEB'))->assertInertia(function (Assert $page) use (&$board) {
        $board = $page->toArray()['props']['board'];
    });

    return collect($board['columns'])->firstWhere('name', 'Done');
}

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    $this->issues = app(IssueService::class);
});

test('Kanban: Done-category issues resolved more than done_clear_days ago leave the board; cleared counts them', function () {
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false, 'done_clear_days' => 7]);
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'));
    $old = makeIssue($this->web, $this->ann, ['title' => 'Old', 'status' => 'In Progress']);
    $this->issues->update($old, $this->ann, ['status' => 'Done']);
    makeIssue($this->web, $this->ann, ['title' => 'Old open']);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'UTC'));
    makeIssue($this->web, $this->ann, ['title' => 'Recent', 'status' => 'Done']);
    $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00', 'UTC'));

    $done = doneColumn($this->ann);
    expect(collect($done['issues'])->pluck('title')->all())->toBe(['Recent'])->and($done['cleared'])->toBe(1);

    // Still in search, the list view, REST search and reports.
    apiAs($this->ann);
    PmServer::tool(SearchIssues::class, ['project' => 'WEB', 'q' => 'Old'])->assertOk()->assertSee('WEB-1');
    $this->getJson('/api/v1/issues?project=WEB&status=Done')->assertOk()->assertJsonPath('meta.total', 2);
    PmServer::tool(GetBoard::class, ['project' => 'WEB'])->assertOk()->assertDontSee('"title":"Old"')->assertSee('"cleared":1');
    $this->getJson('/api/v1/projects/WEB/board')->assertOk()->assertJsonPath('data.columns.3.cleared', 1);
    $report = app(ReportService::class)->report($this->web->refresh(), $this->ann, 'cycle_time', ['from' => '2026-11-25', 'to' => '2026-12-09']);
    expect(collect($report['rows'])->pluck('key')->all())->toContain('WEB-1');
});

test('the web list view still shows cleared issues', function () {
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false, 'done_clear_days' => 1]);
    $this->travel(-5)->days();
    makeIssue($this->web, $this->ann, ['title' => 'Old', 'status' => 'Done']);
    $this->travelBack();

    expect(doneColumn($this->ann)['cleared'])->toBe(1);
    $this->actingAs($this->ann)->get(w('/projects/WEB/issues?status[]=Done'))->assertOk()->assertSee('Old');
});

test('Scrum with no completed sprint clears nothing, however old', function () {
    $this->travel(-100)->days();
    makeIssue($this->web, $this->ann, ['title' => 'Ancient', 'status' => 'Done']);
    $this->travelBack();

    expect(doneColumn($this->ann))->issues->toHaveCount(1)->cleared->toBe(0);
});

test('Scrum: issues resolved before the latest completed sprint ended are cleared, Won\'t do included', function () {
    // Completed 5 Dec 18:00; WEB-1 Done 3 Dec and WEB-2 Won't do 4 Dec are cleared; one resolved after stays.
    reportSprintFixture($this->web, $this->ann);
    makeIssue($this->web, $this->ann, ['title' => 'After', 'status' => 'Done']);

    $done = doneColumn($this->ann);
    expect(collect($done['issues'])->pluck('title')->all())->toBe(['After'])->and($done['cleared'])->toBe(2);
});

test('a filtered board counts only cleared issues that match the filter', function () {
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false, 'done_clear_days' => 1]);
    $this->travel(-5)->days();
    makeIssue($this->web, $this->ann, ['title' => 'Bug', 'status' => 'Done', 'type' => 'bug']);
    makeIssue($this->web, $this->ann, ['title' => 'Task', 'status' => 'Done']);
    $this->travelBack();

    $board = null;
    $this->actingAs($this->ann)->get(w('/projects/WEB?type=bug'))->assertInertia(function (Assert $page) use (&$board) {
        $board = $page->toArray()['props']['board'];
    });
    expect(collect($board['columns'])->firstWhere('name', 'Done')['cleared'])->toBe(1);
});

/** Titles the web list view shows for $query. */
function listTitles(User $as, string $query): array
{
    $titles = null;
    test()->actingAs($as)->get(w("/projects/WEB/issues?{$query}"))->assertOk()->assertInertia(function (Assert $page) use (&$titles) {
        $titles = collect($page->toArray()['props']['issues']['data'])->pluck('title')->sort()->values()->all();
    });

    return $titles;
}

test('cleared=true lists exactly the Done issues the board cleared, with the board filters kept (Kanban)', function () {
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false, 'done_clear_days' => 7]);
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'));
    makeIssue($this->web, $this->ann, ['title' => 'Old mine', 'status' => 'Done', 'assignee' => $this->ann->email]);
    makeIssue($this->web, $this->ann, ['title' => 'Old other', 'status' => 'Done']);
    makeIssue($this->web, $this->ann, ['title' => 'Old epic', 'status' => 'Done', 'type' => 'epic']);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'UTC'));
    makeIssue($this->web, $this->ann, ['title' => 'Recent mine', 'status' => 'Done', 'assignee' => $this->ann->email]);
    $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00', 'UTC'));

    $mine = 'assignee[]='.urlencode($this->ann->email);
    $board = null;
    $this->actingAs($this->ann)->get(w("/projects/WEB?{$mine}"))->assertInertia(function (Assert $page) use (&$board) {
        $board = collect($page->toArray()['props']['board']['columns'])->firstWhere('name', 'Done');
    });

    expect($board['cleared'])->toBe(1)
        ->and(listTitles($this->ann, "status[]=Done&cleared=true&{$mine}"))->toBe(['Old mine'])
        ->and(listTitles($this->ann, 'status[]=Done&cleared=true'))->toBe(['Old mine', 'Old other'])
        ->and(listTitles($this->ann, 'status[]=Done&cleared=false'))->toBe(['Old epic', 'Recent mine']);
});

test('cleared=true follows the latest completed sprint (Scrum) and is empty with none', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Before any sprint', 'status' => 'Done']);
    expect(listTitles($this->ann, 'cleared=true'))->toBe([]);

    reportSprintFixture($this->web, $this->ann);
    makeIssue($this->web, $this->ann, ['title' => 'After', 'status' => 'Done']);

    $done = doneColumn($this->ann);
    $cleared = listTitles($this->ann, 'cleared=true');
    expect($cleared)->toHaveCount($done['cleared'])->and($cleared)->not->toContain('After');
});
