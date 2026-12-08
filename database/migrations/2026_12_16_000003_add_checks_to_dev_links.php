<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 7 (spec 7.14, owner decision): a PR row keeps the latest result per check from GitHub's check_run and status events
 * (`checks`), and `external_id` compares case-sensitively, so branches `Web-1-x` and `web-1-x` are two rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dev_links', function (Blueprint $table) {
            $table->json('checks')->nullable()->after('check_status');
            // The unique (issue_id, type, external_id) index stays; it now compares bytes.
            $table->string('external_id', 255)->collation('utf8mb4_bin')->change();
        });
    }

    public function down(): void
    {
        Schema::table('dev_links', function (Blueprint $table) {
            $table->dropColumn('checks');
            $table->string('external_id', 255)->collation('utf8mb4_unicode_ci')->change();
        });
    }
};
