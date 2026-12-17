<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recipes: a dish built from ingredients. Each recipe has its own private food (is_private) carrying the computed
 * per-100 g values, so plans, logs and search treat it like any food. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('food_id')->unique()->constrained('foods');
            $table->foreignId('nutritionist_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('photo_path')->nullable();
            $table->unsignedSmallInteger('servings')->default(1);
            $table->decimal('cooked_weight_g', 8, 1)->nullable();
            $table->json('instructions')->nullable();
            $table->json('tags')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('previous_recipe_id')->nullable()->constrained('recipes')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['nutritionist_id', 'archived_at']);
        });

        Schema::create('recipe_ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_id')->constrained('recipes')->cascadeOnDelete();
            // restrict: a food a recipe uses cannot be deleted, not even around the admin screen.
            $table->foreignId('food_id')->constrained('foods')->restrictOnDelete();
            $table->decimal('quantity_g', 8, 1);
            $table->string('note')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['recipe_id', 'sort_order']);
            $table->index('food_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_ingredients');
        Schema::dropIfExists('recipes');
    }
};
