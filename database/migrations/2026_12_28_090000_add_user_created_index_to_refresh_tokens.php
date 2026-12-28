<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "When was this nutritionist last here?" is the newest token of one user. An
 * account in daily use gets thousands of tokens a year; with this the answer is
 * one step in the index instead of reading them all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refresh_tokens', fn (Blueprint $table) => $table->index(['user_id', 'created_at']));
    }

    public function down(): void
    {
        Schema::table('refresh_tokens', fn (Blueprint $table) => $table->dropIndex(['user_id', 'created_at']));
    }
};
