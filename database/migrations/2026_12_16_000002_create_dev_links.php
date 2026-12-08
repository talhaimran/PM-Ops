<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Step 7 (spec 7.14, 7-R14): branches, commits and PRs linked to an issue. Written only by DevLinkService; they stay after a disconnect. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dev_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('github_connection_id')->nullable()->constrained()->nullOnDelete();
            // branch, commit or pr.
            $table->string('type', 10);
            // owner/repo:branch, owner/repo@sha or owner/repo#12.
            $table->string('external_id', 255);
            $table->string('title', 255);
            // open, draft, merged or closed (PRs only).
            $table->string('state', 10)->nullable();
            // passing, failing or pending (PRs only).
            $table->string('check_status', 10)->nullable();
            // A PR's head or a commit: check events arrive by SHA.
            $table->string('sha', 40)->nullable();
            $table->string('url', 500);
            $table->timestamp('source_updated_at')->nullable();
            $table->timestamps();
            // Also the (issue_id, type) index the panel and filters read by.
            $table->unique(['issue_id', 'type', 'external_id']);
            $table->index(['github_connection_id', 'sha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dev_links');
    }
};
