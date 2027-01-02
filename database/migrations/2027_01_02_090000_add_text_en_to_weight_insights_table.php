<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weight_insights', function (Blueprint $table) {
            // The explanation for a reader in English: null until one asks. `is_fallback` and `fallback_reason` stay
            // about text_ar; this one's reason is null when the words are the model's.
            $table->string('text_en', 500)->nullable()->after('text_ar');
            $table->string('fallback_reason_en', 80)->nullable()->after('fallback_reason');
        });
    }

    public function down(): void
    {
        Schema::table('weight_insights', function (Blueprint $table) {
            $table->dropColumn(['text_en', 'fallback_reason_en']);
        });
    }
};
