<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A nutritionist's own food: usable by her and her patients only, never in the shared catalogue. */
    public function up(): void
    {
        Schema::table('foods', function (Blueprint $table) {
            $table->boolean('is_private')->default(false);
            $table->index(['is_private', 'submitted_by']);
        });
    }

    public function down(): void
    {
        Schema::table('foods', function (Blueprint $table) {
            $table->dropIndex(['is_private', 'submitted_by']);
            $table->dropColumn('is_private');
        });
    }
};
