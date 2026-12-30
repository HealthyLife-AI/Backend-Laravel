<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\RefreshToken;
use App\Models\User;
use App\Support\AccountActivity;
use App\Support\RegionalCountry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Every nutritionist account on the platform: how many clients and recipes each has, and when each was last here. */
class AdminNutritionistController extends Controller
{
    /**
     * The country a nutritionist works in. Admin only: a nutritionist sees theirs (the login / me payload)
     * but has no way to change it, so they cannot pick the regional costs they read.
     */
    public function setCountry(Request $request, User $nutritionist): JsonResponse
    {
        abort_unless($nutritionist->hasRole('nutritionist'), 404);

        $data = $request->validate(['country' => ['required', Rule::in(RegionalCountry::codes())]]);
        $nutritionist->forceFill(['country' => $data['country']])->save();

        return response()->json(['id' => $nutritionist->id, 'country' => $nutritionist->country]);
    }

    public function index(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        // Optional; a value it does not know shows everyone.
        $activity = AccountActivity::tryFrom((string) $request->query('activity', ''));

        $found = fn (): Builder => User::role('nutritionist')->when($term !== '', fn ($q) => $q->where(
            fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")
        ));
        $listed = fn (): Builder => $activity === null ? $found() : $activity->narrow($found());

        $page = $listed()
            ->with('nutritionistProfile')
            ->addSelect(['last_active_at' => RefreshToken::newestTimeOf('users.id')])
            // A dish is added once: a later version is an edit, and one archived since was still added.
            ->withMax(['recipes as last_recipe_at' => fn ($q) => $q->withoutGlobalScopes()->where('version', 1)], 'created_at')
            ->withCasts(['last_active_at' => 'datetime', 'last_recipe_at' => 'datetime'])
            ->withCount([
                'subscribers as clients_count' => fn ($q) => $q->withoutGlobalScopes(),
                'subscribers as active_clients_count' => fn ($q) => $q->withoutGlobalScopes()->active(),
                // The same recipes their own list shows, so an older version of a dish is not counted again.
                'recipes as recipes_count' => fn ($q) => $q->withoutGlobalScopes()->whereNull('archived_at'),
            ])
            // id breaks created_at ties (rows made in the same second), so
            // paging is stable instead of depending on the engine's order.
            ->latest()
            ->latest('id')
            ->paginate(20);

        // The list shows demo accounts (badged); the totals count real nutritionists only.
        $realTotal = $listed()->notDemo()->count();

        return response()->json([
            'countries' => config('countries.list'),
            'data' => collect($page->items())->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'clinic_name' => $user->nutritionistProfile?->clinic_name,
                'country' => $user->country ?: RegionalCountry::default(),
                'clients_count' => (int) $user->clients_count,
                'active_clients_count' => (int) $user->active_clients_count,
                'recipes_count' => (int) $user->recipes_count,
                'last_recipe_at' => $user->last_recipe_at?->toIso8601String(),
                'last_active_at' => $user->last_active_at?->toIso8601String(),
                'activity' => AccountActivity::of($user->last_active_at)->value,
                'is_demo' => (bool) $user->is_demo,
                'created_at' => $user->created_at?->toIso8601String(),
            ]),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $realTotal,
                'demo_count' => $page->total() - $realTotal,
                'per_page' => $page->perPage(),
                ...AccountActivity::summary(fn () => $found()->notDemo()),
            ],
        ]);
    }
}
