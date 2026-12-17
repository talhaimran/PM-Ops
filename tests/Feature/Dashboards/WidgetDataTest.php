<?php

use App\Enums\AgentLevel;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\CommentService;
use App\Services\DashboardService;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Services\SavedFilterService;
use App\Services\SprintService;
use App\Services\StatusService;
use App\Services\VersionService;
use Carbon\CarbonImmutable;

// 10-R14: each widget's data is computed for the viewer; a widget whose project or saved filter they can't see shows nothing.

beforeEach(function () {
    $this->ann = User::factory()->create(['name' => 'Ann']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->vic = asWorkspaceMember(addMember($this->web, User::factory()->create(['name' => 'Vic']), ProjectRole::Viewer));
    $this->dashboards = app(DashboardService::class);
    $this->data = fn ($widget, User $viewer) => $this->dashboards->widgetData($widget->refresh(), $viewer);
});

test('Review Focus 2: on one shared dashboard a Viewer of WEB and the Admin of both see their own numbers', function () {
    makeIssue($this->web, $this->ann, ['assignee' => $this->vic->email]);
    makeIssue($this->web, $this->ann, ['assignee' => $this->ann->email, 'priority' => 'high']);
    makeIssue($this->ops, $this->ann, ['assignee' => $this->ann->email, 'title' => 'Ops secret']);
    $d = $this->dashboards->create($this->ann, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $mine = $this->dashboards->addWidget($d, $this->ann, 'assigned_to_me', []);
    $ops = $this->dashboards->addWidget($d, $this->ann, 'breakdown', ['project' => 'OPS', 'by' => 'status']);
    $web = $this->dashboards->addWidget($d, $this->ann, 'breakdown', ['project' => 'WEB', 'by' => 'priority']);

    expect(($this->data)($mine, $this->ann)['data']['open'])->toBe(2)
        ->and(($this->data)($mine, $this->vic)['data']['open'])->toBe(1)
        ->and(collect(($this->data)($mine, $this->vic)['data']['issues'])->pluck('key')->all())->toBe(['WEB-1']);

    expect(collect(($this->data)($ops, $this->ann)['data']['rows'])->sum('count'))->toBe(1);
    $hidden = ($this->data)($ops, $this->vic);
    expect($hidden)->toBe(['data' => null, 'history_limited' => false, 'unavailable' => "You can't see this widget's project."]);

    expect(collect(($this->data)($web, $this->vic)['data']['rows'])->mapWithKeys(fn ($r) => [$r['label'] => $r['count']])->all())->toBe(['High' => 1, 'Medium' => 1]);
    // The whole dashboard as vic: nothing of OPS.
    expect(json_encode($this->dashboards->widgets($d, $this->vic)))->not->toContain('Ops secret')->not->toContain('OPS');
});

test('a saved-filter widget runs the filter for the viewer, and one they can\'t see is unavailable', function () {
    makeIssue($this->web, $this->ann, ['type' => 'bug']);
    makeIssue($this->ops, $this->ann, ['type' => 'bug']);
    $filter = app(SavedFilterService::class)->create($this->ann, ['name' => 'Bugs', 'filter' => ['type' => ['bug']]]);
    $d = $this->dashboards->create($this->ann, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $list = $this->dashboards->addWidget($d, $this->ann, 'saved_filter', ['saved_filter' => $filter->id]);
    $count = $this->dashboards->addWidget($d, $this->ann, 'saved_filter', ['saved_filter' => $filter->id, 'display' => 'count']);

    expect(($this->data)($list, $this->ann)['data'])->toMatchArray(['name' => 'Bugs', 'total' => 2])
        ->and(collect(($this->data)($list, $this->ann)['data']['issues'])->pluck('key')->all())->toBe(['OPS-1', 'WEB-1'])
        ->and(($this->data)($count, $this->ann)['data'])->toBe(['name' => 'Bugs', 'total' => 2]);
    // ann's private filter: vic can't see it.
    expect(($this->data)($count, $this->vic)['unavailable'])->toBe("You can't see this widget's project.");

    // Shared with WEB, it runs inside WEB for everyone.
    app(SavedFilterService::class)->update($filter, $this->ann, ['visibility' => 'project', 'project' => 'WEB']);
    expect(($this->data)($count, $this->vic)['data']['total'])->toBe(1)->and(($this->data)($count, $this->ann)['data']['total'])->toBe(1);
});

test('sprint progress, version progress and the report widgets count only visible issues, in the unit', function () {
    $sprint = app(SprintService::class)->create($this->web, ['name' => 'S1']);
    makeIssue($this->web, $this->ann, ['sprint' => 'S1', 'story_points' => 3]);
    makeIssue($this->web, $this->ann, ['sprint' => 'S1', 'story_points' => 5, 'status' => 'Done']);
    app(SprintService::class)->start($sprint, ['end_date' => now()->addWeek()->toDateString()], $this->ann);
    $version = app(VersionService::class)->create($this->web, $this->ann, ['name' => '1.0']);
    app(IssueService::class)->update(Issue::where('number', 1)->where('project_id', $this->web->id)->sole(), $this->ann, ['fix_versions' => ['1.0']]);

    $d = $this->dashboards->create($this->ann, ['name' => 'Team']);
    $progress = $this->dashboards->addWidget($d, $this->ann, 'sprint_progress', ['project' => 'WEB']);
    $release = $this->dashboards->addWidget($d, $this->ann, 'version_progress', ['project' => 'WEB', 'version' => '1.0']);
    $burndown = $this->dashboards->addWidget($d, $this->ann, 'burndown', ['project' => 'WEB']);
    $velocity = $this->dashboards->addWidget($d, $this->ann, 'velocity', ['project' => 'WEB']);

    expect(($this->data)($progress, $this->vic)['data'])->toMatchArray(['issues' => 2, 'issues_done' => 1, 'unit' => 'points', 'estimate_total' => 8, 'estimate_done' => 5])
        ->and(($this->data)($progress, $this->vic)['data']['sprint']['name'])->toBe('S1')
        ->and(($this->data)($release, $this->vic)['data'])->toMatchArray(['version' => '1.0', 'open' => 1])
        ->and(($this->data)($burndown, $this->vic)['data']['report'])->toBe('burndown')
        ->and(($this->data)($velocity, $this->vic)['data']['rows'])->toBe([]);

    // Sprints off: the sprint widgets say why.
    $this->web->forceFill(['sprints_enabled' => false])->save();
    expect(($this->data)($burndown, $this->vic)['unavailable'])->toBe('WEB has sprints turned off.')
        ->and(($this->data)($progress, $this->vic)['unavailable'])->toBe('WEB has sprints turned off.');
});

test('Review Focus 3: recent activity, created vs resolved and cumulative flow stop at history_days and say so', function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 10:00:00', 'UTC'));
    makeIssue($this->web, $this->ann, ['title' => 'Old one']);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'UTC'));
    makeIssue($this->web, $this->ann, ['title' => 'New one', 'status' => 'Done']);
    $d = $this->dashboards->create($this->ann, ['name' => 'Team']);
    $activity = $this->dashboards->addWidget($d, $this->ann, 'recent_activity', ['project' => 'WEB']);
    $cvr = $this->dashboards->addWidget($d, $this->ann, 'created_vs_resolved', ['project' => 'WEB', 'days' => 90]);
    $cfd = $this->dashboards->addWidget($d, $this->ann, 'cumulative_flow', ['project' => 'WEB']);

    $open = ($this->data)($activity, $this->ann);
    expect($open['history_limited'])->toBeFalse()->and(collect($open['data'])->pluck('issue')->unique()->values()->all())->toBe(['WEB-2', 'WEB-1']);

    app(Entitlements::class)->set($this->ws, Entitlement::HistoryDays, '30', 'override');
    $clipped = ($this->data)($activity, $this->ann);
    expect($clipped['history_limited'])->toBeTrue()->and(collect($clipped['data'])->pluck('issue')->unique()->values()->all())->toBe(['WEB-2']);
    $rows = ($this->data)($cvr, $this->ann);
    expect($rows['history_limited'])->toBeTrue()->and(count($rows['data']['rows']))->toBe(30)
        ->and(collect($rows['data']['rows'])->sum('created'))->toBe(1)->and(collect($rows['data']['rows'])->sum('resolved'))->toBe(1)
        ->and($rows['data']['rows'][0]['date'])->toBe('2026-11-11');
    expect(($this->data)($cfd, $this->ann)['history_limited'])->toBeFalse();
    $this->dashboards->updateWidget($cfd, $this->ann, ['settings' => ['project' => 'WEB']]);
    app(Entitlements::class)->set($this->ws, Entitlement::HistoryDays, '20', 'override');
    expect(($this->data)($cfd, $this->ann)['history_limited'])->toBeTrue();
});

test('my mentions, watching and pending approvals are the viewer\'s own, and an agent sees only its projects', function () {
    $webIssue = makeIssue($this->web, $this->ann);
    $opsIssue = makeIssue($this->ops, $this->ann);
    app(CommentService::class)->add($webIssue, $this->ann, "Hi @{$this->vic->email}");
    $carol = addMember($this->ops, User::factory()->create(), ProjectRole::Member);
    app(CommentService::class)->add($opsIssue, $carol, 'Hi @'.$this->ann->email);
    [$agent] = makeAgent($this->ann);
    $done = app(StatusService::class)->resolveFor($this->web, 'Done');
    app(ApprovalService::class)->requestDone($webIssue->setRelation('project', $this->web), $this->ann, $agent, $done, 'done');
    app(ApprovalService::class)->requestDone($opsIssue->setRelation('project', $this->ops), $this->ann, $agent, app(StatusService::class)->resolveFor($this->ops, 'Done'), 'done');
    $d = $this->dashboards->create($this->ann, ['name' => 'Mine']);
    $mentions = $this->dashboards->addWidget($d, $this->ann, 'my_mentions', []);
    $approvals = $this->dashboards->addWidget($d, $this->ann, 'pending_approvals', []);
    $watching = $this->dashboards->addWidget($d, $this->ann, 'watching', []);

    expect(collect(($this->data)($mentions, $this->vic)['data'])->pluck('issue.key')->all())->toBe(['WEB-1'])
        ->and(collect(($this->data)($mentions, $this->ann)['data'])->pluck('issue.key')->all())->toBe(['OPS-1'])
        ->and(collect(($this->data)($approvals, $this->ann)['data']['requests'])->pluck('issue')->sort()->values()->all())->toBe(['OPS-1', 'WEB-1'])
        ->and(($this->data)($approvals, $this->vic)['data'])->toBe(['requests' => [], 'more' => 0])
        ->and(collect(($this->data)($watching, $this->ann)['data'])->pluck('key')->sort()->values()->all())->toBe(['OPS-1', 'WEB-1']);

    // An agent limited to WEB sees WEB's only.
    $limited = apiAs($this->ann, AgentLevel::Write, ['WEB']);
    expect(collect(($this->data)($approvals, $limited)['data']['requests'])->pluck('issue')->all())->toBe(['WEB-1'])
        ->and(collect(($this->data)($watching, $limited)['data'])->pluck('key')->all())->toBe(['WEB-1'])
        ->and(($this->data)($mentions, $limited)['data'])->toBe([]);
});

test('pending approvals shows the 10 oldest requests and how many more wait', function () {
    [$agent] = makeAgent($this->ann);
    $done = app(StatusService::class)->resolveFor($this->web, 'Done');
    foreach (range(1, 12) as $i) {
        app(ApprovalService::class)->requestDone(makeIssue($this->web, $this->ann)->setRelation('project', $this->web), $this->ann, $agent, $done, 'done');
    }
    $widget = $this->dashboards->addWidget($this->dashboards->create($this->ann, ['name' => 'Mine']), $this->ann, 'pending_approvals', []);

    $data = ($this->data)($widget, $this->ann)['data'];
    expect(collect($data['requests'])->pluck('issue')->all())->toBe(array_map(fn ($n) => "WEB-{$n}", range(1, 10)))
        ->and($data['more'])->toBe(2);
});
