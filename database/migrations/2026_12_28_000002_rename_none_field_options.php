<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Step 11 PR 4 review: lowercase "none" is the Empty filter keyword, so an option named exactly that couldn't be filtered.
 * Renames it to "None" (ids, and so values, stay; a field can't also have "None", names are unique in any case). Not audited.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('custom_fields')->where('options', 'like', '%"none"%')->orderBy('id')->each(function ($row) {
            $options = array_map(fn ($o) => $o['name'] === 'none' ? array_merge($o, ['name' => 'None']) : $o, json_decode($row->options, true));
            DB::table('custom_fields')->where('id', $row->id)->update(['options' => json_encode($options)]);
        });
    }

    /** Renaming back would bring the bug back, so down() leaves the names. */
    public function down(): void {}
};
