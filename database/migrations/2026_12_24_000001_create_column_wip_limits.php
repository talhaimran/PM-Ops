<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Step 10 (10-R10): an optional WIP limit per board column. down() refuses while limits exist: they are project settings. */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL DDL isn't transactional: drop what a failed earlier run left (empty, so nothing is lost).
        $this->down();

        Schema::create('column_wip_limits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('column_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('limit');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('column_wip_limits') && ($rows = DB::table('column_wip_limits')->count())) {
            throw new RuntimeException("Can't roll back: {$rows} WIP limits would be lost. Note them, then delete them.");
        }
        Schema::dropIfExists('column_wip_limits');
    }
};
