<?php

namespace Tests\Feature\Admin;

use App\Models\Subscriber;
use App\Models\User;
use Carbon\CarbonInterface;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** «آخر نشاط»: the admin sees who still uses the dashboard and who stopped, from session times alone. */
class NutritionistActivityTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->freezeSecond();
    }

    /** A nutritionist whose sessions were made this many days ago. */
    private function nutritionist(string $name, array $daysAgo = [], array $attributes = []): User
    {
        $user = User::factory()->nutritionist()->create(['name' => $name] + $attributes);
        array_map(fn ($days) => $this->sessionMade($user, now()->subDays($days)), $daysAgo);

        return $user;
    }

    private function sessionMade(User $user, CarbonInterface $at): void
    {
        $user->refreshTokens()->forceCreate([
            'token_hash' => Str::random(64), 'expires_at' => $at->copy()->addDays(30), 'user_agent' => 'Test browser', 'ip_address' => '203.0.113.7',
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function list(string $query = '')
    {
        $admin = User::where('email', 'admin@example.test')->first() ?? User::factory()->admin()->create(['email' => 'admin@example.test']);

        return $this->getJson('/api/v1/admin/nutritionists'.$query, $this->bearerFor($admin))->assertOk();
    }

    public function test_each_nutritionist_comes_with_the_last_time_they_used_the_dashboard(): void
    {
        $this->nutritionist('Going', [40, 2, 1]);
        $this->nutritionist('On the edge', [7]);
        $this->nutritionist('Away', [40, 8]);
        $this->nutritionist('Still away', [30]);
        $this->nutritionist('Stopped', [90, 31]);
        $this->nutritionist('No session');

        $rows = collect($this->list()->json('data'))->keyBy('name');

        $this->assertSame(now()->subDay()->toIso8601String(), $rows['Going']['last_active_at']);
        $this->assertSame(now()->subDays(8)->toIso8601String(), $rows['Away']['last_active_at']);
        $this->assertNull($rows['No session']['last_active_at']);
        $this->assertEquals(
            ['Going' => 'active', 'On the edge' => 'active', 'Away' => 'away', 'Still away' => 'away', 'Stopped' => 'stopped', 'No session' => 'none'],
            $rows->map(fn ($row) => $row['activity'])->all(),
        );
    }

    public function test_the_page_is_told_how_many_are_going_away_and_stopped(): void
    {
        $this->nutritionist('Zzq one', [1]);
        $this->nutritionist('Zzq two', [3]);
        $this->nutritionist('B', [12]);
        $this->nutritionist('C', [60]);
        $this->nutritionist('D');
        $this->nutritionist('Demo', [1], ['is_demo' => true]);

        // Every page gets the whole platform's counts; demo accounts are left out, as in `total`.
        $this->list()
            ->assertJsonPath('meta.activity', ['active' => 2, 'away' => 1, 'stopped' => 1, 'none' => 1])
            ->assertJsonPath('meta.activity_days', ['active' => 7, 'away' => 30])
            ->assertJsonPath('meta.total', 5);
        $this->list('?q=Zzq')->assertJsonPath('meta.activity', ['active' => 2, 'away' => 0, 'stopped' => 0, 'none' => 0]);
    }

    public function test_the_list_can_be_narrowed_to_one_activity(): void
    {
        $this->nutritionist('Going', [1]);
        $this->nutritionist('Away', [12]);
        $this->nutritionist('Stopped', [60]);
        $this->nutritionist('No session');

        foreach (['active' => 'Going', 'away' => 'Away', 'stopped' => 'Stopped', 'none' => 'No session'] as $activity => $name) {
            $this->list("?activity={$activity}")
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.name', $name)
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath('meta.demo_count', 0)
                // The counts stay whole, so the other choices keep their numbers.
                ->assertJsonPath('meta.activity', ['active' => 1, 'away' => 1, 'stopped' => 1, 'none' => 1]);
        }

        $this->list('?activity=anything-else')->assertJsonCount(4, 'data');
    }

    public function test_signing_in_and_going_on_using_the_dashboard_both_count(): void
    {
        $now = now();
        $this->nutritionist('Real', [], ['email' => 'real@example.test']);

        $this->travelTo($now->copy()->subDays(10));
        $token = $this->postJson('/api/v1/auth/login', ['email' => 'real@example.test', 'password' => 'password'])->assertOk()->json('refresh_token');
        $this->travelTo($now);
        $this->list()->assertJsonPath('data.0.last_active_at', $now->copy()->subDays(10)->toIso8601String())->assertJsonPath('data.0.activity', 'away');

        // What the dashboard sends by itself every JWT_TTL minutes while someone works in it.
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $token])->assertOk();
        $this->list()->assertJsonPath('data.0.last_active_at', $now->toIso8601String())->assertJsonPath('data.0.activity', 'active');
    }

    public function test_only_the_time_is_sent_and_nothing_about_the_device_or_the_patients(): void
    {
        $user = $this->nutritionist('Going', [1]);
        $patient = Subscriber::factory()->active()->create(['nutritionist_id' => $user->id]);

        $answer = $this->list('?q=Going');

        $this->assertSame(
            ['id', 'name', 'email', 'phone', 'clinic_name', 'country', 'clients_count', 'active_clients_count', 'recipes_count', 'last_recipe_at', 'last_active_at', 'activity', 'is_demo', 'created_at'],
            array_keys($answer->json('data.0')),
        );
        foreach (['203.0.113.7', 'Test browser', $patient->user->name] as $private) {
            $this->assertStringNotContainsString($private, $answer->getContent());
        }
    }
}
