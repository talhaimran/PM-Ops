<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Step 7 (spec 7.14, 7-R1): a project's outgoing webhooks. The secret is stored encrypted (Webhook's `encrypted` cast). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('url', 2048);
            $table->json('events');
            // A FilterService normalized filter; filter_name is the saved filter it was copied from (display only).
            $table->json('filter')->nullable();
            $table->string('filter_name', 120)->nullable();
            $table->text('secret');
            $table->boolean('active')->default(true);
            // failures or filter_owner_left (7-R8, 7-R10).
            $table->string('disabled_reason', 20)->nullable();
            $table->unsignedInteger('failure_count')->default(0);
            // The person who last saved it: the filter runs with their visibility.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhooks');
    }
};
