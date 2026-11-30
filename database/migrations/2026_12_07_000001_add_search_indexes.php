<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 4 (4-R6, 4-R8): full-text search on issues and comments, and indexes for the filter model's date and agent fields.
 * The first FULLTEXT index on a table makes InnoDB rebuild it (adding FTS_DOC_ID): on big issues/comments tables run this in a quiet window.
 */
return new class extends Migration
{
    /** [table, index name, columns, fulltext] */
    private const INDEXES = [
        ['issues', 'issues_title_description_fulltext', ['title', 'description'], true],
        ['comments', 'comments_body_fulltext', ['body'], true],
        ['activities', 'activities_via_issue_id_index', ['via', 'issue_id'], false],
        ['activities', 'activities_agent_id_issue_id_index', ['agent_id', 'issue_id'], false],
        ['issues', 'issues_resolved_at_index', ['resolved_at'], false],
        ['issues', 'issues_due_date_index', ['due_date'], false],
        ['issues', 'issues_updated_at_index', ['updated_at'], false],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $name, $columns, $fulltext]) {
            // MySQL DDL isn't transactional: a retry after a failed run must not fail on what exists.
            if (! Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $fulltext ? $t->fullText($columns, $name) : $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, $name, , $fulltext]) {
            // MySQL dropped the foreign key's own agent_id index once (agent_id, issue_id) covered it; the key needs one back first.
            if ($name === 'activities_agent_id_issue_id_index' && ! Schema::hasIndex('activities', ['agent_id'])) {
                Schema::table('activities', fn (Blueprint $t) => $t->index('agent_id', 'activities_agent_id_foreign'));
            }
            if (Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $fulltext ? $t->dropFullText($name) : $t->dropIndex($name));
            }
        }
    }
};
