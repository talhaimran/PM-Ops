<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 8-R15: the Release notes built-in role (read only: its notes are the run's comment, never published). */
return new class extends Migration
{
    private const NAME = 'Release notes';

    public function up(): void
    {
        if (DB::table('agent_roles')->whereNull('workspace_id')->where('name', self::NAME)->exists()) {
            return;
        }
        DB::table('agent_roles')->insert([
            'name' => self::NAME,
            'instructions' => 'You draft release notes. Read the version named in the request, or this issue\'s fix version, and write short Markdown notes grouped into Features, Fixes and Improvements.',
            'allowed_tools' => json_encode(['read_issue', 'read_version']),
            'apply_mode' => 'propose',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Past runs keep their copy of the role's name (role_id goes null).
        DB::table('agent_roles')->whereNull('workspace_id')->where('name', self::NAME)->delete();
    }
};
