<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Step 7 (spec 7.14, 7-R14): a project's connected GitHub repos. Token and webhook secret are stored encrypted (GithubConnection's casts). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('github_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            // owner/name, lowercased.
            $table->string('repo', 140);
            // The unguessable part of the connection's inbound URL (/github/webhook/{hook_id}).
            $table->uuid('hook_id')->unique();
            $table->text('token');
            $table->text('webhook_secret');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'repo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('github_connections');
    }
};
