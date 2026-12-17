<?php

use App\Models\User;
use App\Services\DashboardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 10-R13: dashboards and dashboard_widgets up/down/up on realistic rows. DDL commits in MySQL, so this lives in Integration.

test('down refuses while dashboards exist, then drops both tables; up again recreates them; other rows untouched', function () {
    $migration = require database_path('migrations/2026_12_25_000001_create_dashboards.php');
    $ann = User::factory()->create();
    $web = makeProject($ann, 'WEB');
    makeIssue($web, $ann, ['story_points' => 3]);
    $dashboard = app(DashboardService::class)->ensureDefault($ann, $web->workspace);
    $snapshot = fn () => [DB::table('issues')->get()->map(fn ($r) => (array) $r)->all(), DB::table('projects')->get()->map(fn ($r) => (array) $r)->all()];
    $before = $snapshot();

    try {
        expect(DB::table('dashboard_widgets')->where('dashboard_id', $dashboard->id)->count())->toBe(5)
            ->and(fn () => $migration->down())->toThrow(RuntimeException::class, "Can't roll back: 1 dashboards would be lost");

        DB::table('dashboards')->delete();
        expect(DB::table('dashboard_widgets')->count())->toBe(0);
        $migration->down();
        expect(Schema::hasTable('dashboards'))->toBeFalse()->and(Schema::hasTable('dashboard_widgets'))->toBeFalse()->and($snapshot())->toEqual($before);

        $migration->up();
        expect(Schema::hasColumns('dashboards', ['workspace_id', 'user_id', 'project_id', 'name', 'visibility']))->toBeTrue()
            ->and(Schema::hasColumns('dashboard_widgets', ['dashboard_id', 'type', 'settings', 'x', 'y', 'w', 'h']))->toBeTrue()
            ->and(collect(Schema::getIndexes('dashboards'))->pluck('columns')->all())->toContain(['workspace_id', 'user_id'], ['project_id'])
            ->and($snapshot())->toEqual($before);
    } finally {
        DB::table('dashboards')->delete();
        $migration->down();
        $migration->up();
    }
});
