<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 5 (5-D4, 5-R12, 5-R13): an issue's Team (a group on its project) and, on a mention row, the group whose @handle
 * brought that person in. Both go back to null when the group is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->after('assignee_id')->constrained()->nullOnDelete();
        });
        Schema::table('mentions', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mentions', fn (Blueprint $table) => $table->dropConstrainedForeignId('group_id'));
        Schema::table('issues', fn (Blueprint $table) => $table->dropConstrainedForeignId('group_id'));
    }
};
