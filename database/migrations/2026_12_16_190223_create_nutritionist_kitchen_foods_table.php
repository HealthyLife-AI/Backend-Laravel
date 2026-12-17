<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «مطبخي»: the foods a nutritionist keeps close, starred from the food search or the plan editor.
 * Additive. One row per nutritionist and food; her patients see her kitchen first in the search.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nutritionist_kitchen_foods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nutritionist_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('food_id')->constrained('foods')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['nutritionist_id', 'food_id']);
            $table->index('food_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nutritionist_kitchen_foods');
    }
};
