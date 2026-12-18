<?php

namespace App\Http\Controllers\Api\Recipes;

use App\Http\Controllers\Controller;
use App\Http\Requests\Recipes\StoreRecipeRequest;
use App\Http\Resources\RecipeResource;
use App\Models\Recipe;
use App\Services\Recipes\RecipeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** A nutritionist's recipes. Isolation comes from the Recipe model's scope: another nutritionist's id is a 404. */
class RecipeController extends Controller
{
    public function __construct(private RecipeService $recipes) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $recipes = Recipe::query()
            ->with('ingredients.food')
            ->when($request->boolean('archived'), fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->latest('id')
            ->paginate($request->integer('per_page', 20));

        return RecipeResource::collection($recipes);
    }

    public function store(StoreRecipeRequest $request): JsonResponse
    {
        $recipe = $this->recipes->save($request->user(), null, $request->validated());

        return (new RecipeResource($recipe))->response()->setStatusCode(201);
    }

    public function show(Recipe $recipe): RecipeResource
    {
        return new RecipeResource($recipe->load('ingredients.food'));
    }

    public function update(StoreRecipeRequest $request, Recipe $recipe): RecipeResource
    {
        return new RecipeResource($this->recipes->save($request->user(), $recipe, $request->validated()));
    }

    /** Moves the plans that use an older version of this recipe onto it, re-checking allergens per plan. */
    public function updatePlans(Request $request, Recipe $recipe): JsonResponse
    {
        return response()->json($this->recipes->updatePlans($recipe, $request->user()));
    }

    /** Archives: the recipe leaves lists and search, and plans that use it keep working. */
    public function destroy(Recipe $recipe): JsonResponse
    {
        $recipe->forceFill(['archived_at' => now()])->save();

        return response()->json(null, 204);
    }
}
