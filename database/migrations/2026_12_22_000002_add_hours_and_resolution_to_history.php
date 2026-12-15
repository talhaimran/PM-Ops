<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 10 (10-D1, 10-R4): hour estimates (halves) next to story points, the unit on estimate history, both values on sprint
 * scope events and the resolution on status history. Backfill: a Done-category status row gets the issue's resolution when it
 * is the issue's latest status row, else "done" (before step 1 only "last column = Done" existed). MySQL DDL commits per
 * statement, so up() and down() resume after a partial run. down() refuses while any hour value exists: dropping the
 * columns would lose them (and narrowing would cut halves).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('issues', 'estimate_hours') || Schema::table('issues', fn (Blueprint $t) => $t->decimal('estimate_hours', 5, 1)->unsigned()->nullable()->after('story_points'));
        Schema::hasColumn('estimate_history', 'unit') || Schema::table('estimate_history', fn (Blueprint $t) => $t->string('unit', 6)->default('points')->after('issue_id'));
        Schema::table('estimate_history', function (Blueprint $t) {
            $t->decimal('from_estimate', 6, 1)->unsigned()->nullable()->change();
            $t->decimal('to_estimate', 6, 1)->unsigned()->nullable()->change();
        });
        Schema::hasColumn('sprint_scope_events', 'estimate_hours') || Schema::table('sprint_scope_events', fn (Blueprint $t) => $t->decimal('estimate_hours', 5, 1)->unsigned()->nullable()->after('estimate'));
        Schema::hasColumn('issue_status_history', 'resolution') || Schema::table('issue_status_history', fn (Blueprint $t) => $t->string('resolution', 20)->nullable()->after('to_category'));
        // Rows are inserted in time order per issue (the step 1 backfill too), so the highest id is the latest.
        DB::statement("UPDATE issue_status_history h JOIN issues ON issues.id = h.issue_id
                LEFT JOIN (SELECT issue_id, MAX(id) AS last_id FROM issue_status_history GROUP BY issue_id) l ON l.last_id = h.id
                SET h.resolution = IF(l.last_id IS NULL, 'done', coalesce(issues.resolution, 'done'))
                WHERE h.to_category = 'done' AND h.resolution IS NULL");
    }

    public function down(): void
    {
        $count = fn (string $table, string $column, ?string $unit = null) => Schema::hasColumn($table, $column)
            ? DB::table($table)->when($unit, fn ($q) => $q->where($column, $unit), fn ($q) => $q->whereNotNull($column))->count() : 0;
        $issues = $count('issues', 'estimate_hours');
        $history = $count('estimate_history', 'unit', 'hours');
        $events = $count('sprint_scope_events', 'estimate_hours');
        if ($issues + $history + $events) {
            throw new RuntimeException("Can't roll back: {$issues} issues have hour estimates, {$history} estimate history rows are in hours, {$events} sprint scope events carry hours. Clear them first; rolling back would lose them.");
        }

        Schema::hasColumn('issue_status_history', 'resolution') && Schema::table('issue_status_history', fn (Blueprint $t) => $t->dropColumn('resolution'));
        Schema::hasColumn('sprint_scope_events', 'estimate_hours') && Schema::table('sprint_scope_events', fn (Blueprint $t) => $t->dropColumn('estimate_hours'));
        // Every row is in points now, so whole numbers: the values narrow back unchanged.
        Schema::table('estimate_history', function (Blueprint $t) {
            $t->unsignedInteger('from_estimate')->nullable()->change();
            $t->unsignedInteger('to_estimate')->nullable()->change();
        });
        Schema::hasColumn('estimate_history', 'unit') && Schema::table('estimate_history', fn (Blueprint $t) => $t->dropColumn('unit'));
        Schema::hasColumn('issues', 'estimate_hours') && Schema::table('issues', fn (Blueprint $t) => $t->dropColumn('estimate_hours'));
    }
};
