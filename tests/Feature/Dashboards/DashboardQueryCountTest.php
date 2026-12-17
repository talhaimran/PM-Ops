<?php

use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\CommentService;
use App\Services\DashboardService;
use App\Services\SavedFilterService;
use App\Services\SprintService;
use App\Services\StatusService;
use App\Services\VersionService;
use Illuminate\Support\Facades\DB;

// 10-R14: the page loads all widgets in one request with a fixed number of queries per widget type, however much data.

function dashboardSettings(int $filterId): array
{
    return [
        'saved_filter' => ['saved_filter' => $filterId], 'assigned_to_me' => [], 'watching' => [], 'my_mentions' => [],
        'sprint_progress' => ['project' => 'WEB'], 'burndown' => ['project' => 'WEB'], 'velocity' => ['project' => 'WEB'],
        'cumulative_flow' => ['project' => 'WEB'], 'cycle_time' => ['project' => 'WEB'], 'breakdown' => ['project' => 'WEB', 'by' => 'assignee'],
        'created_vs_resolved' => ['project' => 'WEB'], 'version_progress' => ['project' => 'WEB', 'version' => '1.0'],
        'pending_approvals' => [], 'recent_activity' => ['project' => 'WEB'],
    ];
}

/** $n issues in WEB, in S1 and 1.0, assigned to and watched by ann, each with a comment from bob mentioning her and an agent's Done request. */
function dashboardBulk($t, int $n): void
{
    $done = app(StatusService::class)->resolveFor($t->web, 'Done');
    foreach (range(1, $n) as $i) {
        $issue = makeIssue($t->web, $t->ann, ['sprint' => 'S1', 'fix_versions' => ['1.0'], 'assignee' => $t->ann->email, 'story_points' => 2]);
        app(CommentService::class)->add($issue, $t->bob, 'Look @'.$t->ann->email);
        app(ApprovalService::class)->requestDone($issue->setRelation('project', $t->web), $t->ann, $t->agent, $done, 'done');
    }
}

test('20 widgets cost the sum of each type\'s fixed queries, from 2 issues to 32', function () {
    $this->ann = User::factory()->create();
    makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->bob = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    [$this->agent] = makeAgent($this->ann);
    $sprint = app(SprintService::class)->create($this->web, ['name' => 'S1']);
    app(VersionService::class)->create($this->web, $this->ann, ['name' => '1.0']);
    $filter = app(SavedFilterService::class)->create($this->ann, ['name' => 'Bugs', 'filter' => ['type' => ['task']]]);
    $settings = dashboardSettings($filter->id);
    dashboardBulk($this, 2);
    app(SprintService::class)->start($sprint, ['end_date' => now()->addWeek()->toDateString()], $this->ann);
    $service = app(DashboardService::class);

    $n = 0;
    DB::listen(function () use (&$n) {
        $n++;
    });
    $count = function ($dashboard) use ($service, &$n) {
        $dashboard = $dashboard->fresh();
        $n = 0;
        $out = $service->widgets($dashboard, $this->ann);

        return [$n, $out];
    };

    // One widget of each type alone: its cost over an empty dashboard.
    [$base] = $count($service->create($this->ann, ['name' => 'Empty']));
    $cost = [];
    foreach ($settings as $type => $s) {
        $one = $service->create($this->ann, ['name' => $type]);
        $service->addWidget($one, $this->ann, $type, $s);
        [$q, $out] = $count($one);
        expect($out[0])->not->toHaveKey('unavailable');
        $cost[$type] = $q - $base;
    }

    // 20 widgets: every type, then six repeats.
    $types = [...array_keys($settings), 'burndown', 'assigned_to_me', 'breakdown', 'recent_activity', 'saved_filter', 'my_mentions'];
    $big = $service->create($this->ann, ['name' => 'Big']);
    foreach ($types as $type) {
        $service->addWidget($big, $this->ann, $type, $settings[$type]);
    }
    $expected = $base + collect($types)->sum(fn ($t) => $cost[$t]);
    [$small] = $count($big);
    dashboardBulk($this, 30);
    [$large, $out] = $count($big);

    expect($small)->toBe($expected)->and($large)->toBe($expected)
        ->and(collect($out)->pluck('unavailable')->filter()->all())->toBe([])
        ->and(collect($cost)->max())->toBeLessThan(20);
});
