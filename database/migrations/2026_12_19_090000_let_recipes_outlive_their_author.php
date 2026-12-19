<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The same for the plans she created: a plan of a patient who moved to another nutritionist must not be deleted
     * with her account (`meal_plans.created_by` used to cascade). Her templates are removed by the account deletion.
     *
     * A recipe a plan or a meal log uses must not vanish with its author's account: the link to the author
     * becomes nullable and is cleared (not cascaded) when she is deleted. The account deletion removes her
     * unused recipes itself. A recipe without an author is read-only: no nutritionist's scope matches it.
     */
    public function up(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->dropForeign(['nutritionist_id']);
        });

        Schema::table('recipes', function (Blueprint $table) {
            $table->unsignedBigInteger('nutritionist_id')->nullable()->change();
            $table->foreign('nutritionist_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('meal_plans', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
        });

        Schema::table('meal_plans', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable()->change();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Not reversed: it would delete the recipes of deleted authors.
    }
};
