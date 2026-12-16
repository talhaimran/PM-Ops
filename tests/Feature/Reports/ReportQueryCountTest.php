<?php

use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Project;
use App\Models\User;
use App\Services\ReportService;
use App\Services\VersionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// Each report reads its history in a fixed number of queries, however many sprints and issues (20 sprints × 200 issues).

/** $count completed sprints of $per issues each, numbered after the existing ones, with status, estimate, sprint and version history. */
function reportBulkSprints(Project $project, User $user, int $versionId, int $count, int $per): void
{
    $type = IssueType::where('workspace_id', $project->workspace_id)->where('key', 'task')->value('id');
    $statuses = $project->statuses()->get()->keyBy('category.value');
    $sprintNo = $project->sprints()->count();
    $number = (int) Issue::withTrashed()->where('project_id', $project->id)->max('number');
    for ($s = 1; $s <= $count; $s++) {
        $start = CarbonImmutable::parse('2026-10-01 10:00:00', 'UTC')->addDays(2 * ($sprintNo + $s));
        $sprint = DB::table('sprints')->insertGetId(['project_id' => $project->id, 'name' => 'S'.($sprintNo + $s), 'state' => 'completed', 'start_date' => $start->toDateString(),
            'end_date' => $start->addDay()->toDateString(), 'started_at' => $start, 'completed_at' => $start->addDay(), 'created_at' => $start, 'updated_at' => $start]);
        $issues = [];
        foreach (range(1, $per) as $i) {
            $number++;
            $issues[] = ['project_id' => $project->id, 'number' => $number, 'title' => "Bulk {$number}", 'issue_type_id' => $type, 'priority' => 'medium',
                'status_id' => $statuses['done']->id, 'resolution' => 'done', 'story_points' => 2, 'sprint_id' => $sprint, 'rank' => $number * 1024, 'reporter_id' => $user->id,
                'created_at' => $start->subHour(), 'updated_at' => $start];
        }
        DB::table('issues')->insert($issues);
        $ids = DB::table('issues')->where('sprint_id', $sprint)->pluck('id');
        $who = ['user_id' => $user->id, 'via' => 'web'];
        DB::table('issue_status_history')->insert($ids->flatMap(fn ($id) => [
            ['issue_id' => $id, 'to_status_id' => $statuses['to_do']->id, 'to_category' => 'to_do', 'resolution' => null, 'created_at' => $start->subHour(), ...$who],
            ['issue_id' => $id, 'to_status_id' => $statuses['in_progress']->id, 'to_category' => 'in_progress', 'resolution' => null, 'created_at' => $start->addHour(), ...$who],
            ['issue_id' => $id, 'to_status_id' => $statuses['done']->id, 'to_category' => 'done', 'resolution' => 'done', 'created_at' => $start->addHours(5), ...$who],
        ])->all());
        DB::table('estimate_history')->insert($ids->map(fn ($id) => ['issue_id' => $id, 'unit' => 'points', 'to_estimate' => 2, 'created_at' => $start->subHour(), ...$who])->all());
        DB::table('sprint_scope_events')->insert($ids->map(fn ($id) => ['sprint_id' => $sprint, 'issue_id' => $id, 'event' => 'joined', 'estimate' => 2, 'created_at' => $start->subHour(), ...$who])->all());
        DB::table('issue_fix_versions')->insert($ids->map(fn ($id) => ['issue_id' => $id, 'version_id' => $versionId])->all());
        DB::table('issue_scope_events')->insert($ids->map(fn ($id) => ['issue_id' => $id, 'scope' => 'version', 'scope_id' => $versionId, 'event' => 'joined', 'created_at' => $start->subHour(), ...$who])->all());
    }
}

test('every report runs a fixed number of queries from 1 sprint of 2 issues to 20 sprints of 200', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'));
    $ann = User::factory()->create();
    $web = makeProject($ann, 'WEB');
    $version = app(VersionService::class)->create($web, $ann, ['name' => '1.0']);
    $cases = [
        'burndown' => ['sprint' => 'S1'], 'sprint' => ['sprint' => 'S1'], 'velocity' => [],
        'burnup' => ['version' => '1.0', 'from' => '2026-10-01'], 'cumulative_flow' => ['from' => '2026-10-01'], 'cycle_time' => ['from' => '2026-10-01'],
    ];
    $n = 0;
    DB::listen(function () use (&$n) {
        $n++;
    });
    $counts = function () use ($cases, $web, $ann, &$n) {
        return collect($cases)->map(function ($params, $report) use ($web, $ann, &$n) {
            $project = $web->fresh();
            $n = 0;
            $result = app(ReportService::class)->report($project, $ann, $report, $params);

            return [$n, $result];
        });
    };

    reportBulkSprints($web, $ann, $version->id, 1, 2);
    $small = $counts();
    reportBulkSprints($web, $ann, $version->id, 19, 200);
    $large = $counts();

    expect($large->map(fn ($r) => $r[0])->all())->toBe($small->map(fn ($r) => $r[0])->all())
        ->and($small->map(fn ($r) => $r[0])->min())->toBeGreaterThan(5)->and($small->map(fn ($r) => $r[0])->max())->toBeLessThan(15)
        ->and(collect($large['velocity'][1]['rows'])->pluck('committed')->all())->toBe(array_fill(0, 8, 400))
        ->and(collect($large['burnup'][1]['series'][0]['points'])->last()['y'])->toBe(7604)
        ->and(count($large['cycle_time'][1]['rows']))->toBe(3802);
});
