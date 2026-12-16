<?php

use App\Models\User;
use App\Services\VersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 10-R19: issue_scope_events up/down/up on realistic rows. DDL commits in MySQL, so this lives in Integration.

test('up creates the table without touching other rows; down refuses while events exist, then drops it; up again', function () {
    $migration = require database_path('migrations/2026_12_23_000001_create_issue_scope_events.php');
    $ann = User::factory()->create();
    $web = makeProject($ann, 'WEB');
    app(VersionService::class)->create($web, $ann, ['name' => '1.0']);
    $epic = makeIssue($web, $ann, ['type' => 'epic']);
    makeIssue($web, $ann, ['fix_versions' => ['1.0'], 'parent' => $epic->key, 'story_points' => 3]);
    $snapshot = fn () => [DB::table('issues')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), DB::table('issue_fix_versions')->get()->map(fn ($r) => (array) $r)->all()];
    $before = $snapshot();

    try {
        expect(DB::table('issue_scope_events')->count())->toBe(2);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, "Can't roll back: 2 issue scope events would be lost");
        expect(Schema::hasTable('issue_scope_events'))->toBeTrue()->and(DB::table('issue_scope_events')->count())->toBe(2);

        DB::table('issue_scope_events')->delete();
        $migration->down();
        expect(Schema::hasTable('issue_scope_events'))->toBeFalse()->and($snapshot())->toEqual($before);

        $migration->up();
        expect(Schema::hasColumns('issue_scope_events', ['id', 'issue_id', 'scope', 'scope_id', 'event', 'user_id', 'agent_id', 'via', 'created_at']))->toBeTrue()
            ->and(collect(Schema::getIndexes('issue_scope_events'))->pluck('columns')->all())->toContain(['issue_id'], ['scope', 'scope_id', 'created_at'])
            ->and($snapshot())->toEqual($before);
        // A partial earlier run left an empty table: up() again finishes.
        $migration->up();
        expect(Schema::hasTable('issue_scope_events'))->toBeTrue();
    } finally {
        DB::table('issue_scope_events')->delete();
        $migration->down();
        $migration->up();
    }
});
