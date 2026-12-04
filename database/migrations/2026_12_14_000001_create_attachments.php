<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 6 (spec 7.8, 6-R1): files on issues and comments. workspace_id is on the row (not reached through the project)
 * because storage is summed per workspace on every upload. Rows count toward storage until purged, soft-deleted or not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            // Where it was uploaded: a comment (inline in it), or null for the panel and the description.
            $table->foreignId('comment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained()->nullOnDelete();
            $table->string('via', 16);
            $table->string('name', 200);
            // Sniffed from the stored bytes, never the client's.
            $table->string('mime', 127);
            $table->unsignedBigInteger('size');
            $table->string('path');
            $table->string('thumb_path')->nullable();
            $table->softDeletes();
            $table->timestamps();
            // The storage sum reads only this index.
            $table->index(['workspace_id', 'size']);
            $table->index(['issue_id', 'deleted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
