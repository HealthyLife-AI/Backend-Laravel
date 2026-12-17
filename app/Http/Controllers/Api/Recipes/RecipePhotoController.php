<?php

namespace App\Http\Controllers\Api\Recipes;

use App\Http\Controllers\Controller;
use App\Http\Resources\RecipeResource;
use App\Models\Food;
use App\Models\Recipe;
use App\Services\Recipes\RecipePhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A recipe's photo: upload (resized), stream, remove. Owner only for now. */
class RecipePhotoController extends Controller
{
    public function __construct(private RecipePhotoService $photos) {}

    public function store(Request $request, Recipe $recipe): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192']]);

        try {
            $this->photos->store($recipe, $request->file('photo'));
        } catch (RuntimeException) {
            return response()->json(['message' => 'The photo could not be read.', 'errors' => ['photo' => ['unreadable']]], 422);
        }

        return (new RecipeResource($recipe->fresh()->load('ingredients.food')))->response();
    }

    public function show(Recipe $recipe): StreamedResponse
    {
        abort_if($recipe->photo_path === null, 404);

        return Storage::disk('recipes')->response($recipe->photo_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /** Through the food, whose visibility scope already decides who may see it (including after a transfer). */
    public function forFood(Food $food): StreamedResponse
    {
        $recipe = $food->recipe;
        abort_if($recipe === null || $recipe->photo_path === null, 404);

        return Storage::disk('recipes')->response($recipe->photo_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    public function destroy(Recipe $recipe): JsonResponse
    {
        $this->photos->remove($recipe);
        $recipe->forceFill(['photo_path' => null])->save();

        return response()->json(null, 204);
    }
}
