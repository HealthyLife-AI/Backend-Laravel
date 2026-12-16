<?php

namespace Tests\Feature\Foods;

use App\Models\Food;
use App\Models\FoodRegionalCost;
use App\Models\HealthProfile;
use App\Models\Meal;
use App\Models\MealItem;
use App\Models\MealPlan;
use App\Models\Subscriber;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * Kuwait starts with no regional data: no cost rows, no Kuwait-specific foods.
 * A Kuwaiti nutritionist and her patients must then see every cost as unknown
 * (no «اقتصادي» badge), never the Palestinian value, and everything else must
 * work as it does in Palestine.
 */
class KuwaitRegionTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $admin;

    private User $kw;

    private User $kwPatient;

    private Subscriber $kwSubscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->admin()->create();
        $this->kw = User::factory()->nutritionist()->create();
        $this->kwPatient = User::factory()->client($this->kw)->create();
        $this->kwSubscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->kw->id, 'user_id' => $this->kwPatient->id]);
    }

    /** The way a nutritionist becomes Kuwaiti in production: the admin sets it. */
    private function makeKuwaiti(): TestResponse
    {
        return $this->putJson("/api/v1/admin/nutritionists/{$this->kw->id}/country", ['country' => 'KW'], $this->bearerFor($this->admin));
    }

    private function food(array $attributes = []): Food
    {
        return Food::factory()->create($attributes + ['allergens' => []]);
    }

    public function test_the_admin_can_set_a_nutritionist_to_kuwait(): void
    {
        $this->makeKuwaiti()->assertOk()->assertExactJson(['id' => $this->kw->id, 'country' => 'KW']);

        $list = $this->getJson('/api/v1/admin/nutritionists', $this->bearerFor($this->admin))->assertOk();
        $this->assertSame('الكويت', $list->json('countries.KW'));
        $this->assertSame('KW', $this->getJson('/api/v1/auth/me', $this->bearerFor($this->kw))->assertOk()->json('country'));
    }

    public function test_with_no_kuwaiti_data_every_cost_is_unknown_never_the_palestinian_value(): void
    {
        $this->makeKuwaiti()->assertOk();
        $psCheap = $this->food(['name_en' => 'Zed rice', 'cost_tier' => 'economical']);
        $this->food(['name_en' => 'Zed lentils', 'cost_tier' => 'standard']);
        FoodRegionalCost::create(['food_id' => $psCheap->id, 'country' => 'YE', 'cost_tier' => 'economical']);

        foreach ([$this->kw, $this->kwPatient] as $viewer) {
            $tiers = collect($this->getJson('/api/v1/foods/search?q=Zed', $this->bearerFor($viewer))->assertOk()->json('data'))->pluck('cost_tier')->unique()->all();
            $this->assertSame([null], $tiers);

            $this->getJson('/api/v1/foods/search?q=Zed&economical=1', $this->bearerFor($viewer))->assertOk()
                ->assertJsonPath('meta.total', 0);
        }

        $this->assertContains('cost_tier', $this->getJson('/api/v1/foods/search?q=Zed+rice', $this->bearerFor($this->kw))->json('data.0.missing'), 'listed as still to review');
    }

    public function test_a_kuwaiti_plan_shows_no_cost_badge_and_her_own_cost_applies_at_once(): void
    {
        $this->makeKuwaiti()->assertOk();
        $food = $this->food(['name_en' => 'Zed bread', 'cost_tier' => 'economical']);
        $plan = MealPlan::create(['subscriber_id' => $this->kwSubscriber->id, 'created_by' => $this->kw->id, 'status' => 'active', 'activated_at' => now()]);
        $meal = Meal::create(['meal_plan_id' => $plan->id, 'name' => 'lunch', 'sort_order' => 0]);
        MealItem::create(['meal_id' => $meal->id, 'food_id' => $food->id, 'quantity_grams' => 100, 'sort_order' => 0]);

        $this->getJson('/api/v1/me/meal-plan', $this->bearerFor($this->kwPatient))->assertOk()
            ->assertJsonPath('meals.0.items.0.cost_tier', null);

        $this->putJson("/api/v1/foods/{$food->id}/cost", ['cost_tier' => 'economical'], $this->bearerFor($this->kw))->assertOk()
            ->assertExactJson(['food_id' => $food->id, 'country' => 'KW', 'cost_tier' => 'economical']);

        $this->getJson('/api/v1/me/meal-plan', $this->bearerFor($this->kwPatient))->assertOk()
            ->assertJsonPath('meals.0.items.0.cost_tier', 'economical');
        $this->assertSame('economical', $food->fresh()->cost_tier, 'the Palestinian value is untouched');
    }

    public function test_the_ai_draft_for_kuwait_marks_no_food_economical_until_she_does(): void
    {
        $this->makeKuwaiti()->assertOk();
        $this->food(['name_en' => 'Aaa ps cheap', 'cost_tier' => 'economical']);
        $mine = $this->food(['name_en' => 'Zzz kw cheap']);
        FoodRegionalCost::create(['food_id' => $mine->id, 'country' => 'KW', 'cost_tier' => 'economical']);

        config(['ai.base_url' => 'https://fake-llm.test', 'ai.api_key' => 'k', 'ai.model' => 'm']);
        HealthProfile::create(['subscriber_id' => $this->kwSubscriber->id, 'weight_kg' => 70, 'height_cm' => 165, 'age' => 30, 'gender' => 'female', 'activity_level' => 'light', 'daily_calorie_needs' => 1900]);
        Http::fake(['*' => Http::response(null, 500)]);

        $this->postJson("/api/v1/clients/{$this->kwSubscriber->id}/meal-plans/ai-draft", ['prefer_economical' => true], $this->bearerFor($this->kw))->assertSuccessful();

        $payload = null;
        Http::assertSent(function ($request) use (&$payload): bool {
            $payload ??= json_decode($request['messages'][1]['content'], true);

            return true;
        });

        $column = array_search('cost_tier', $payload['food_columns'], true);
        $rows = collect($payload['available_foods'])->keyBy(fn ($row) => $row[1]);
        $this->assertNull($rows['Aaa ps cheap'][$column]);
        $this->assertSame('economical', $rows['Zzz kw cheap'][$column]);
        $this->assertSame('Zzz kw cheap', $payload['available_foods'][0][1], 'her economical food leads the menu');
    }

    /** Kuwait is UTC+3 all year, the same as the default clinic zone, so its days and reminders already line up. */
    public function test_kuwait_keeps_the_default_clinic_offset_all_year(): void
    {
        foreach (['2026-01-15 12:00', '2026-07-15 12:00'] as $moment) {
            $this->assertSame(
                CarbonImmutable::parse($moment, (string) config('scheduling.timezone'))->utcOffset(),
                CarbonImmutable::parse($moment, 'Asia/Kuwait')->utcOffset(),
            );
        }
    }
}
