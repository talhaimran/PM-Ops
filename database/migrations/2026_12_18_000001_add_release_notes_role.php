<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 8-R15: the Release notes built-in role (read only: its notes are the run's comment, never published). */
return new class extends Migration
{
    private const NAME = 'Release notes';

    private const INSTRUCTIONS = 'You draft release notes. Read the version named in the request, or this issue\'s fix version, and write short Markdown notes grouped into Features, Fixes and Improvements.';

    private const TOOLS = ['read_issue', 'read_version'];

    private const APPLY_MODE = 'propose';

    public function up(): void
    {
        if (DB::table('agent_roles')->whereNull('workspace_id')->where('name', self::NAME)->exists()) {
            return;
        }
        DB::table('agent_roles')->insert([
            'name' => self::NAME,
            'instructions' => self::INSTRUCTIONS,
            'allowed_tools' => json_encode(self::TOOLS),
            'apply_mode' => self::APPLY_MODE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Only the row up() inserts: a global "Release notes" row that was there before (other instructions, tools or apply mode) stays.
        // shortcut: a row identical to ours in every field can't be told apart without a marker column; add one if that ever matters.
        // Past runs keep their copy of the role's name (role_id goes null).
        DB::table('agent_roles')->whereNull('workspace_id')->where('name', self::NAME)->where('instructions', self::INSTRUCTIONS)->where('apply_mode', self::APPLY_MODE)->get(['id', 'allowed_tools'])
            ->filter(fn ($row) => json_decode($row->allowed_tools, true) == self::TOOLS)
            ->each(fn ($row) => DB::table('agent_roles')->where('id', $row->id)->delete());
    }
};
