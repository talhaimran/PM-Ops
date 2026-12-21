<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 10-R11 fix: 'comfortable' (11 characters) didn't fit `board_preferences.density` (10). down() refuses while a value needs the room. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('board_preferences', fn (Blueprint $table) => $table->string('density', 20)->nullable()->change());
    }

    public function down(): void
    {
        if ($rows = DB::table('board_preferences')->whereRaw('CHAR_LENGTH(density) > 10')->count()) {
            throw new RuntimeException("Can't roll back: {$rows} board preferences use a density longer than 10 characters. Change them first.");
        }
        Schema::table('board_preferences', fn (Blueprint $table) => $table->string('density', 10)->nullable()->change());
    }
};
