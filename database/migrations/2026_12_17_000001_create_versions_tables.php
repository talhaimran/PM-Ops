<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->text('description')->nullable();
            $table->date('start_date')->nullable();
            $table->date('release_date')->nullable();
            $table->string('status', 12)->default('unreleased');
            $table->timestamp('released_at')->nullable();
            // 8-D1: the published release notes (Markdown), saved by a person on the release page.
            $table->text('release_notes')->nullable();
            $table->timestamp('release_notes_published_at')->nullable();
            $table->foreignId('release_notes_published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            // The column's collation makes names unique per project in any case.
            $table->unique(['project_id', 'name']);
            $table->index(['project_id', 'status']);
        });

        foreach (['issue_fix_versions', 'issue_affects_versions'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
                $table->foreignId('version_id')->constrained()->cascadeOnDelete();
                $table->primary(['issue_id', 'version_id']);
                $table->index('version_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_affects_versions');
        Schema::dropIfExists('issue_fix_versions');
        Schema::dropIfExists('versions');
    }
};
