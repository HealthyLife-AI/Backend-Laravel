<?php

namespace Tests\Feature\Scheduling;

use App\Models\Food;
use App\Models\MealItem;
use App\Models\NotificationPreference;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Adherence\AdherenceService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * X-01 (audit §10c): a patient's meals fall on the patient's own day. One UTC instant,
 * 2026-11-20 21:30Z, is 23:30 on Friday in Gaza and 00:30 on Saturday in Yemen, so no
 * single server zone files both correctly.
 */
class PatientDayCutsTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        CarbonImmutable::setTestNow('2026-11-21 10:00:00');
    }

    protected function tearDown(): void
    {
        JWT::$timestamp = null;
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** firebase/php-jwt checks exp against time(), not Carbon. */
    private function bearer(User $user): array
    {
        JWT::$timestamp = CarbonImmutable::now()->timestamp;

        return $this->bearerFor($user);
    }

    /** @return array{0: User, 1: Subscriber, 2: User} patient, subscriber, nutritionist */
    private function patientWhoAteAt(string $phoneZone, string $localIso): array
    {
        $nutritionist = User::factory()->nutritionist()->create();
        $client = User::factory()->client($nutritionist)->create();
        $subscriber = Subscriber::factory()->active()->create([
            'nutritionist_id' => $nutritionist->id, 'user_id' => $client->id, 'activated_at' => '2026-11-01 08:00:00',
        ]);
        NotificationPreference::for($client)->fill(['timezone' => $phoneZone])->save();

        $planId = DB::table('meal_plans')->insertGetId([
            'subscriber_id' => $subscriber->id, 'created_by' => $nutritionist->id, 'status' => 'active',
            'activated_at' => '2026-11-01 08:00:00', 'created_at' => '2026-11-01 08:00:00', 'updated_at' => now(),
        ]);
        $mealId = DB::table('meals')->insertGetId([
            'meal_plan_id' => $planId, 'name' => 'dinner', 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $item = MealItem::create(['meal_id' => $mealId, 'food_id' => Food::factory()->create(['calories_per_100g' => 200])->id, 'quantity_grams' => 100, 'sort_order' => 0]);

        $this->postJson('/api/v1/me/meal-logs', [
            'food_id' => $item->food_id, 'meal_item_id' => $item->id, 'quantity_grams' => 100,
            'idempotency_key' => (string) Str::uuid(), 'logged_at' => $localIso,
        ], $this->bearer($client))->assertCreated();

        return [$client, $subscriber, $nutritionist];
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function scenarios(): array
    {
        return [
            'Riyadh server, Gaza patient at 23:30' => ['Asia/Riyadh', 'Asia/Gaza', '2026-11-20T23:30:00+02:00', '2026-11-20'],
            'Gaza server, Yemen patient at 00:30' => ['Asia/Gaza', 'Asia/Aden', '2026-11-21T00:30:00+03:00', '2026-11-21'],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_the_meal_is_filed_on_the_patients_own_day(string $serverZone, string $phoneZone, string $localIso, string $ownDay): void
    {
        config(['scheduling.timezone' => $serverZone]);
        [$client, $subscriber, $nutritionist] = $this->patientWhoAteAt($phoneZone, $localIso);

        $mine = $this->getJson("/api/v1/me/meal-logs?from={$ownDay}&to={$ownDay}", $this->bearer($client))->assertOk();
        $this->assertCount(1, $mine->json('data'), 'the app asking for the patient\'s own day');

        $days = collect($this->getJson("/api/v1/clients/{$subscriber->id}/meal-logs/daily?from=2026-11-19&to=2026-11-22", $this->bearer($nutritionist))
            ->assertOk()->json('days'))->keyBy('date');
        $this->assertCount(1, $days[$ownDay]['logs'], 'the dashboard\'s day view');
        $this->assertEquals(200.0, $days[$ownDay]['logged_calories']);

        $calories = collect(app(AdherenceService::class)->dailyCalories($subscriber, '2026-11-19', '2026-11-22'))->keyBy('date');
        $this->assertEquals(200.0, $calories[$ownDay]['logged_calories'], 'the progress chart');
    }

    public function test_the_default_window_ends_on_the_patients_today(): void
    {
        // 21:45Z on the 20th is 00:45 on the 21st in Yemen, still 23:45 on the 20th in Gaza.
        CarbonImmutable::setTestNow('2026-11-20 21:45:00');
        config(['scheduling.timezone' => 'Asia/Gaza']);
        [, $subscriber, $nutritionist] = $this->patientWhoAteAt('Asia/Aden', '2026-11-21T00:40:00+03:00');

        $this->getJson("/api/v1/clients/{$subscriber->id}/meal-logs/daily", $this->bearer($nutritionist))
            ->assertOk()->assertJsonPath('to', '2026-11-21')->assertJsonCount(1, 'days.0.logs');
    }
}
