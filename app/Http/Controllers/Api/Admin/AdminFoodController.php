<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminFoodRequest;
use App\Http\Resources\FoodResource;
use App\Models\Food;
use App\Services\Foods\FoodRegionalCostService;
use App\Support\RegionalCountry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The admin side of the food catalog: browse everything (any status or
 * source), add foods that go live immediately, correct any food's names
 * or macros, and delete foods nothing uses yet. Review of nutritionist
 * submissions stays on FoodController (pending/approve/reject).
 */
class AdminFoodController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:approved,pending,rejected'],
            'source' => ['nullable', 'in:usda,admin,nutritionist'],
            // What still needs a reviewer: glycemic_index | sodium | tags.
            'missing' => ['nullable', 'in:glycemic_index,sodium,tags'],
            // With missing=tags: which country's cost tier to look for (default PS, i.e. foods.cost_tier).
            'country' => ['nullable', Rule::in(RegionalCountry::codes())],
        ]);

        $term = trim($validated['q'] ?? '');

        $foods = Food::query()
            ->public()
            ->when($validated['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($validated['source'] ?? null, fn ($q, $source) => $q->where('source', $source))
            ->when($validated['missing'] ?? null, fn ($q, $kind) => $q->missing($kind, $validated['country'] ?? null))
            ->with(['nutritionReviewer', 'allRegionalCosts.setter'])
            ->when($term !== '', fn ($q) => $q->search($term), fn ($q) => $q->latest('id'))
            ->paginate(25);

        return FoodResource::collection($foods);
    }

    public function store(AdminFoodRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $food = Food::create([
            ...Arr::except($validated, ['glycemic_index', 'sodium_mg_per_100g', 'nutrition_review_source']),
            'source' => 'admin',
            'status' => 'approved',
            'submitted_by' => $request->user()->id,
        ]);

        $this->applyNutritionValues($food, $validated, $request->user()->id);
        $food->save();

        if ($food->cost_tier !== null || $food->prep_level !== null) {
            $food->forceFill(['tags_reviewed_at' => now(), 'tags_reviewed_by' => $request->user()->id])->save();
        }

        return (new FoodResource($food->load(['nutritionReviewer', 'allRegionalCosts.setter'])))->response()->setStatusCode(201);
    }

    /**
     * Changing a food that plans or logs already use changes what those
     * plans and logs add up to, so the first attempt is answered 409 with
     * how many use it; the admin UI shows that and resends with
     * `confirm_in_use: true` once the admin agrees.
     */
    public function update(AdminFoodRequest $request, Food $food): JsonResponse|FoodResource
    {
        $usage = $this->usage($food);

        // Only nutrition values affect plans and logs; re-tagging (allergens,
        // shopping section, meal slots) needs no in-use confirmation.
        $changesValues = (clone $food)->fill(collect($request->validated())->except(['allergens', 'shopping_section', 'meal_slots', 'cost_tier', 'prep_level', 'glycemic_index', 'sodium_mg_per_100g', 'nutrition_review_source'])->all())->isDirty();

        if ($changesValues && ($usage['meal_plans'] > 0 || $usage['meal_logs'] > 0) && ! $request->boolean('confirm_in_use')) {
            return response()->json([
                'message' => 'This food is used in meal plans or client logs. Resend with confirm_in_use to save.',
                'code' => 'food_in_use_confirm',
                'usage' => $usage,
            ], 409);
        }

        $validated = $request->validated();
        $food->fill(Arr::except($validated, ['glycemic_index', 'sodium_mg_per_100g', 'nutrition_review_source']));
        $this->applyNutritionValues($food, $validated, $request->user()->id);

        // Phase 4, B3: a tag changed by hand is a reviewed tag: who and when.
        if ($food->isDirty(['cost_tier', 'prep_level', 'meal_slots'])) {
            $food->forceFill(['tags_reviewed_at' => now(), 'tags_reviewed_by' => $request->user()->id]);
        }

        $food->save();

        return new FoodResource($food->load(['nutritionReviewer', 'allRegionalCosts.setter']));
    }

    /** Sets a food's cost tier in any country (a regional row); `cost_tier: null` clears it. */
    public function setRegionalCost(Request $request, Food $food, string $country, FoodRegionalCostService $costs): FoodResource
    {
        abort_unless(in_array($country, RegionalCountry::codes(), true), 404);

        $data = $request->validate(['cost_tier' => ['present', 'nullable', Rule::in(Food::COST_TIERS)]]);
        $costs->set($food, $country, $data['cost_tier'], $request->user());

        return new FoodResource($food->load(['nutritionReviewer', 'allRegionalCosts.setter']));
    }

    /**
     * A glycemic index or sodium value in the request (a number, or an explicit null that
     * clears it) is the admin's review: stamped with who and when. With both cleared the
     * source goes too: a source for nothing is noise. Only the keys present are touched.
     *
     * @param  array<string, mixed>  $validated
     */
    private function applyNutritionValues(Food $food, array $validated, int $adminId): void
    {
        $touched = array_key_exists('glycemic_index', $validated) || array_key_exists('sodium_mg_per_100g', $validated);

        $food->forceFill(Arr::only($validated, ['glycemic_index', 'sodium_mg_per_100g', 'nutrition_review_source']));

        if (! $touched) {
            return;
        }

        $food->forceFill(['nutrition_reviewed_at' => now(), 'nutrition_reviewed_by' => $adminId]);

        if ($food->glycemic_index === null && $food->sodium_mg_per_100g === null) {
            $food->forceFill(['nutrition_review_source' => null]);
        }
    }

    /**
     * `meal_items.food_id` and `meal_logs.food_id` restrict deletion (a
     * plan or a client's history would otherwise lose the food it points
     * at), so a food already in use is refused with a clear message
     * instead of a database error — whatever its source.
     *
     * A seeded food (USDA, or one of ArabicFoodSeeder's curated dishes)
     * isn't removed but hidden (`status = rejected`): the row keeps its
     * `usda_fdc_id` / `seed_key`, which is what makes the seeders skip it,
     * so the next seed run doesn't bring it back. Rejected foods are out
     * of search and refused in plans and logs (BR-5). Everything else is
     * deleted outright.
     */
    public function destroy(Food $food): JsonResponse
    {
        $usage = $this->usage($food);

        if ($usage['meal_plans'] > 0 || $usage['meal_logs'] > 0 || $usage['recipes'] > 0) {
            return response()->json([
                'message' => 'This food is used in a meal plan, a client log or a recipe and cannot be deleted.',
                'code' => 'food_in_use',
                'usage' => $usage,
            ], 409);
        }

        if ($food->isSeeded()) {
            $food->update(['status' => 'rejected']);
        } else {
            $food->delete();
        }

        return response()->json(null, 204);
    }

    /** @return array{meal_plans: int, meal_logs: int, recipes: int} */
    private function usage(Food $food): array
    {
        return [
            'meal_plans' => DB::table('meal_items')
                ->join('meals', 'meals.id', '=', 'meal_items.meal_id')
                ->where('meal_items.food_id', $food->id)
                ->distinct()
                ->count('meals.meal_plan_id'),
            'meal_logs' => DB::table('meal_logs')->where('food_id', $food->id)->count(),
            'recipes' => DB::table('recipe_ingredients')->where('food_id', $food->id)->distinct()->count('recipe_id'),
        ];
    }
}
