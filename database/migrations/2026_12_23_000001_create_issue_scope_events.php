<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 10 (10-D2, 10-R19): when an issue joined or left a version (fix versions) or a parent, for burnup scope over time.
 * History starts at deploy: no backfill. scope_id has no foreign key, so a purged parent keeps its rows. down() refuses
 * while rows exist: they can't be rebuilt.
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL DDL isn't transactional: drop what a failed earlier run left (empty, so nothing is lost).
        $this->down();

        Schema::create('issue_scope_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 10);
            $table->unsignedBigInteger('scope_id');
            $table->string('event', 6);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained()->nullOnDelete();
            $table->string('via', 20);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['scope', 'scope_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('issue_scope_events') && ($rows = DB::table('issue_scope_events')->count())) {
            throw new RuntimeException("Can't roll back: {$rows} issue scope events would be lost and can't be rebuilt. Export them first, then delete them.");
        }
        Schema::dropIfExists('issue_scope_events');
    }
};
