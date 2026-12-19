<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Step 11: a user-field value goes with the person's account (WorkspaceMemberService::deleteAccount), instead of blocking it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issue_field_values', function (Blueprint $table) {
            $table->dropForeign(['value_user_id']);
            $table->foreign('value_user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('issue_field_values', function (Blueprint $table) {
            $table->dropForeign(['value_user_id']);
            $table->foreign('value_user_id')->references('id')->on('users');
        });
    }
};
