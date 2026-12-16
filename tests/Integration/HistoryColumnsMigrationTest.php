<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

// 10-D1, 10-R1, 10-R4: hours, the unit and resolution history, and the planning settings. Real migrations (DDL commits in MySQL).

function migrateToBeforePlanning(): void
{
    $paths = collect(File::files(database_path('migrations')))->map(fn ($f) => $f->getPathname())
        ->filter(fn ($p) => basename($p) < '2026_12_22')->sort()->values()->all();

    Artisan::call('migrate:fresh', ['--path' => $paths, '--realpath' => true, '--force' => true]);
}

/** A project with a Won't do issue, a reopened one, one done again, a pre-step-1 issue with no history, sprint and estimate rows. */
function beforePlanningRows(): array
{
    $now = now()->startOfSecond();
    $at = fn (int $day) => $now->copy()->subDays(30 - $day)->toDateTimeString();
    $user = DB::table('users')->insertGetId(['name' => 'demo', 'email' => 'demo@example.com', 'password' => 'x', 'created_at' => $at(0), 'updated_at' => $at(0)]);
    $ws = DB::table('workspaces')->insertGetId(['name' => 'Acme', 'slug' => 'acme', 'created_at' => $at(0), 'updated_at' => $at(0)]);
    $type = DB::table('issue_types')->insertGetId(['workspace_id' => $ws, 'key' => 'task', 'name' => 'Task', 'level' => 0, 'icon' => 'Zap', 'color' => 'amber', 'created_at' => $at(0), 'updated_at' => $at(0)]);
    $project = DB::table('projects')->insertGetId(['workspace_id' => $ws, 'key' => 'WEB', 'name' => 'Web', 'created_at' => $at(0), 'updated_at' => $at(0)]);
    $status = [];
    foreach (['To Do' => 'to_do', 'Done' => 'done'] as $name => $category) {
        $status[$name] = DB::table('statuses')->insertGetId(['workspace_id' => $ws, 'name' => $name, 'category' => $category, 'created_at' => $at(0), 'updated_at' => $at(0)]);
    }
    $sprint = DB::table('sprints')->insertGetId(['project_id' => $project, 'name' => 'S1', 'created_at' => $at(0), 'updated_at' => $at(0)]);
    $n = 0;
    $issue = function (string $in, ?string $resolution, ?int $points) use ($project, $type, $status, $at, &$n) {
        $n++;

        return DB::table('issues')->insertGetId(['project_id' => $project, 'number' => $n, 'title' => "Issue {$n}", 'issue_type_id' => $type, 'priority' => 'medium',
            'status_id' => $status[$in], 'resolution' => $resolution, 'story_points' => $points, 'rank' => $n * 1024, 'created_at' => $at(1), 'updated_at' => $at(1)]);
    };
    $history = fn (int $issue, ?string $from, string $to, int $day) => DB::table('issue_status_history')->insertGetId([
        'issue_id' => $issue, 'from_status_id' => $from ? $status[$from] : null, 'to_status_id' => $status[$to], 'to_category' => $to === 'Done' ? 'done' : 'to_do',
        'user_id' => $user, 'via' => 'web', 'created_at' => $at($day),
    ]);

    $wontDo = $issue('Done', 'wont_do', 3);
    $reopened = $issue('To Do', null, 5);
    $doneTwice = $issue('Done', 'duplicate', null);
    $old = $issue('Done', 'done', 8);
    $rows = [
        'wont_do_open' => $history($wontDo, null, 'To Do', 1), 'wont_do_done' => $history($wontDo, 'To Do', 'Done', 5),
        'reopened_open' => $history($reopened, null, 'To Do', 1), 'reopened_done' => $history($reopened, 'To Do', 'Done', 4), 'reopened_again' => $history($reopened, 'Done', 'To Do', 6),
        'twice_first' => $history($doneTwice, null, 'Done', 1), 'twice_open' => $history($doneTwice, 'Done', 'To Do', 3), 'twice_last' => $history($doneTwice, 'To Do', 'Done', 7),
    ];
    DB::table('estimate_history')->insert(['issue_id' => $reopened, 'from_estimate' => 3, 'to_estimate' => 5, 'user_id' => $user, 'via' => 'web', 'created_at' => $at(2)]);
    DB::table('sprint_scope_events')->insert(['sprint_id' => $sprint, 'issue_id' => $reopened, 'event' => 'joined', 'estimate' => 5, 'user_id' => $user, 'via' => 'web', 'created_at' => $at(2)]);

    return ['issues' => compact('wontDo', 'reopened', 'doneTwice', 'old'), 'history' => $rows, 'project' => $project];
}

function planningSnapshot(): array
{
    return [
        DB::table('issues')->orderBy('id')->get(['id', 'status_id', 'resolution', 'story_points', 'version', 'updated_at'])->map(fn ($r) => (array) $r)->all(),
        DB::table('issue_status_history')->orderBy('id')->get(['id', 'issue_id', 'to_status_id', 'to_category', 'created_at'])->map(fn ($r) => (array) $r)->all(),
        DB::table('estimate_history')->orderBy('id')->get(['id', 'issue_id', 'created_at'])->map(fn ($r) => (array) $r)->all(),
        DB::table('sprint_scope_events')->orderBy('id')->get(['id', 'issue_id', 'event', 'estimate'])->map(fn ($r) => (array) $r)->all(),
    ];
}

test('10-D1/10-R4: up adds hours, unit and resolution with the backfill; down removes them; up again', function () {
    migrateToBeforePlanning();
    $x = beforePlanningRows();
    $before = planningSnapshot();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(Schema::hasColumns('projects', ['estimate_unit', 'sprints_enabled', 'done_clear_days']))->toBeTrue()
        ->and(Schema::hasColumn('issues', 'estimate_hours'))->toBeTrue()
        ->and(Schema::hasColumn('estimate_history', 'unit'))->toBeTrue()
        ->and(Schema::hasColumn('sprint_scope_events', 'estimate_hours'))->toBeTrue()
        ->and(Schema::hasColumn('issue_status_history', 'resolution'))->toBeTrue()
        ->and(planningSnapshot())->toEqual($before);

    $project = DB::table('projects')->find($x['project']);
    expect([$project->estimate_unit, (bool) $project->sprints_enabled, (int) $project->done_clear_days])->toBe(['points', true, 14]);
    $resolution = fn (string $row) => DB::table('issue_status_history')->where('id', $x['history'][$row])->value('resolution');
    // The latest Done row takes the issue's own resolution; earlier Done rows were plain "done" (only the last column existed); open rows none.
    expect($resolution('wont_do_done'))->toBe('wont_do')->and($resolution('wont_do_open'))->toBeNull()
        ->and($resolution('reopened_done'))->toBe('done')->and($resolution('reopened_again'))->toBeNull()
        ->and($resolution('twice_first'))->toBe('done')->and($resolution('twice_last'))->toBe('duplicate');
    expect(DB::table('estimate_history')->value('unit'))->toBe('points')
        ->and((float) DB::table('estimate_history')->value('to_estimate'))->toBe(5.0)
        ->and(DB::table('sprint_scope_events')->value('estimate_hours'))->toBeNull();

    // Whole hours narrow back without loss of the points columns.
    expect(Artisan::call('migrate:rollback', ['--force' => true]))->toBe(0)
        ->and(Schema::hasColumn('issues', 'estimate_hours'))->toBeFalse()
        ->and(Schema::hasColumn('issue_status_history', 'resolution'))->toBeFalse()
        ->and(Schema::hasColumn('estimate_history', 'unit'))->toBeFalse()
        ->and(Schema::hasColumn('projects', 'estimate_unit'))->toBeFalse()
        ->and(planningSnapshot())->toEqual($before)
        ->and(DB::table('estimate_history')->value('to_estimate'))->toBe(5);

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(Schema::hasColumn('issues', 'estimate_hours'))->toBeTrue();
});

test('10-D1: down refuses while hour estimates exist, naming the counts, and changes nothing', function () {
    migrateToBeforePlanning();
    $x = beforePlanningRows();
    Artisan::call('migrate', ['--force' => true]);
    DB::table('issues')->where('id', $x['issues']['reopened'])->update(['estimate_hours' => 2.5]);
    DB::table('estimate_history')->insert(['issue_id' => $x['issues']['reopened'], 'unit' => 'hours', 'from_estimate' => null, 'to_estimate' => 2.5, 'via' => 'web', 'created_at' => now()]);

    expect(fn () => Artisan::call('migrate:rollback', ['--force' => true]))->toThrow(RuntimeException::class, '1 issues have hour estimates, 1 estimate history rows are in hours');
    expect(Schema::hasColumn('issues', 'estimate_hours'))->toBeTrue()
        ->and((float) DB::table('issues')->where('id', $x['issues']['reopened'])->value('estimate_hours'))->toBe(2.5)
        ->and(Schema::hasColumn('projects', 'estimate_unit'))->toBeTrue();

    // Cleared by hand, it rolls back; then the suite's schema is restored.
    DB::table('issues')->update(['estimate_hours' => null]);
    DB::table('estimate_history')->where('unit', 'hours')->delete();
    expect(Artisan::call('migrate:rollback', ['--force' => true]))->toBe(0);
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0);
});
