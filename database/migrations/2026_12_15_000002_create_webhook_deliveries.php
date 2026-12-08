<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Step 7 (spec 7.14, 7-R1, 7-R7): the outbox and 30-day log of a webhook's sends. The id is the X-Pm-Delivery header. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('webhook_id')->constrained()->cascadeOnDelete();
            $table->string('event', 40);
            $table->json('payload');
            // pending, delivered, failed or cancelled.
            $table->string('status', 10)->default('pending');
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('duration_ms')->nullable();
            // The class of failure only ("HTTP 500", "Timed out"), never a response body or an exception message.
            $table->string('error', 300)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['webhook_id', 'created_at']);
            $table->index(['status', 'attempts', 'updated_at']);
            // The daily purge filters on created_at alone.
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
    }
};
