<?php

use App\Models\BoardPreference;
use App\Models\Column;
use App\Models\User;
use App\Services\BoardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 10-R10, 10-R11: column_wip_limits and board_preferences up/down/up on realistic rows. DDL commits in MySQL, so this lives in Integration.

test('down refuses while limits or preferences exist, then drops; up again recreates them; other rows untouched', function () {
    $limits = require database_path('migrations/2026_12_24_000001_create_column_wip_limits.php');
    $prefs = require database_path('migrations/2026_12_24_000002_create_board_preferences.php');
    $ann = User::factory()->create();
    $web = makeProject($ann, 'WEB');
    makeIssue($web, $ann, ['story_points' => 3]);
    $board = app(BoardService::class);
    $board->setWipLimit(Column::where('project_id', $web->id)->where('name', 'In Review')->sole(), $ann, 3);
    $board->savePreferences($web, $ann, ['swimlanes' => 'epic']);
    $snapshot = fn () => [DB::table('issues')->get()->map(fn ($r) => (array) $r)->all(), DB::table('columns')->get()->map(fn ($r) => (array) $r)->all()];
    $before = $snapshot();

    try {
        expect(fn () => $limits->down())->toThrow(RuntimeException::class, "Can't roll back: 1 WIP limits would be lost")
            ->and(fn () => $prefs->down())->toThrow(RuntimeException::class, "Can't roll back: 1 board preferences would be lost");

        DB::table('column_wip_limits')->delete();
        BoardPreference::query()->delete();
        $prefs->down();
        $limits->down();
        expect(Schema::hasTable('column_wip_limits'))->toBeFalse()->and(Schema::hasTable('board_preferences'))->toBeFalse()->and($snapshot())->toEqual($before);

        $limits->up();
        $prefs->up();
        expect(Schema::hasColumns('column_wip_limits', ['id', 'column_id', 'limit']))->toBeTrue()
            ->and(Schema::hasColumns('board_preferences', ['user_id', 'project_id', 'swimlanes', 'density']))->toBeTrue()
            ->and(collect(Schema::getIndexes('board_preferences'))->pluck('columns')->all())->toContain(['user_id', 'project_id'], ['project_id'])
            ->and($snapshot())->toEqual($before);
    } finally {
        DB::table('column_wip_limits')->delete();
        DB::table('board_preferences')->delete();
        $prefs->down();
        $limits->down();
        $limits->up();
        $prefs->up();
    }
});
