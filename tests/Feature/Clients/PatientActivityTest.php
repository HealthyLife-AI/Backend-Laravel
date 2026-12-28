<?php

namespace Tests\Feature\Clients;

use App\Models\Subscriber;
use App\Models\User;
use Carbon\CarbonInterface;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** «آخر نشاط»: a nutritionist sees which of their patients still use the app, as the admin sees it for nutritionists. */
class PatientActivityTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->freezeSecond();
        $this->nutritionist = User::factory()->nutritionist()->create();
    }

    /** A patient whose sessions were made at these times. */
    private function patient(string $name, array $sessions = [], array $attributes = []): Subscriber
    {
        $patient = Subscriber::factory()->active()->forNutritionist($this->nutritionist)->create($attributes);
        $patient->user->update(['name' => $name]);
        array_map(fn (CarbonInterface $at) => $patient->user->refreshTokens()->forceCreate([
            'token_hash' => Str::random(64), 'expires_at' => $at->copy()->addDays(30), 'user_agent' => 'Test phone', 'ip_address' => '203.0.113.7',
            'created_at' => $at, 'updated_at' => $at,
        ]), $sessions);

        return $patient;
    }

    private function read(string $path): array
    {
        return $this->getJson('/api/v1/'.$path, $this->bearerFor($this->nutritionist))->assertOk()->json();
    }

    public function test_each_patient_comes_with_the_last_time_they_used_the_app(): void
    {
        $this->patient('Going', [now()->subDays(40), now()->subHours(3)]);
        $this->patient('Away', [now()->subDays(8)]);
        $this->patient('Stopped', [now()->subDays(90), now()->subDays(31)]);
        $this->patient('Not in yet', [], ['status' => 'pending']);

        $expected = [
            'Going' => ['last_active_at' => now()->subHours(3)->toIso8601String(), 'activity' => 'active'],
            'Away' => ['last_active_at' => now()->subDays(8)->toIso8601String(), 'activity' => 'away'],
            'Stopped' => ['last_active_at' => now()->subDays(31)->toIso8601String(), 'activity' => 'stopped'],
            'Not in yet' => ['last_active_at' => null, 'activity' => 'none'],
        ];
        $rows = collect($this->read('clients')['data'])->keyBy('name');
        $this->assertEquals($expected, $rows->map(fn ($row) => array_intersect_key($row, $expected['Going']))->all());

        // The patient's own page says the same, and neither says from where or on what device.
        foreach ($rows as $name => $row) {
            $page = $this->read("clients/{$row['id']}");
            $this->assertEquals($expected[$name], array_intersect_key($page, $expected['Going']));
            $this->assertStringNotContainsString('203.0.113.7', json_encode([$row, $page]));
            $this->assertStringNotContainsString('Test phone', json_encode([$row, $page]));
        }
    }

    public function test_a_meal_logged_since_counts_and_is_still_known_after_a_password_reset(): void
    {
        $patient = $this->patient('Logs', [now()->subDays(3)], ['last_logged_at' => now()->subDays(2)]);
        $this->patient('Came back', [now()->subHour()], ['last_logged_at' => now()->subDays(20)]);
        $lastActive = fn () => collect($this->read('clients')['data'])->pluck('last_active_at', 'name')->all();

        $expected = ['Logs' => now()->subDays(2)->toIso8601String(), 'Came back' => now()->subHour()->toIso8601String()];
        $this->assertEquals($expected, $lastActive());

        // Resetting a password deletes the patient's sessions. They were still here two days ago.
        $this->postJson("/api/v1/clients/{$patient->id}/reset-password", [], $this->bearerFor($this->nutritionist))->assertSuccessful();
        $this->assertEquals($expected, $lastActive());
    }

    public function test_signing_in_and_going_on_using_the_app_both_count(): void
    {
        $now = now();
        $patient = $this->patient('Real', [], ['status' => 'pending']);
        $patient->user->forceFill(['username' => 'real.patient'])->save();
        $row = fn () => array_intersect_key($this->read('clients')['data'][0], ['last_active_at' => 1, 'activity' => 1]);

        $this->travelTo($now->copy()->subDays(10));
        $token = $this->postJson('/api/v1/auth/login', ['username' => 'real.patient', 'password' => 'password'])->assertOk()->json('refresh_token');
        $this->travelTo($now);
        $this->assertEquals(['last_active_at' => $now->copy()->subDays(10)->toIso8601String(), 'activity' => 'away'], $row());

        // What the app sends by itself every JWT_TTL minutes while someone uses it.
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $token])->assertOk();
        $this->assertEquals(['last_active_at' => $now->toIso8601String(), 'activity' => 'active'], $row());
    }

    public function test_a_longer_list_asks_the_database_no_more_often(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->read('clients')['data'];

            return count(DB::getQueryLog());
        };

        $this->patient('One', [now()->subDay()]);
        $queries(); // The first request also loads the permissions.
        $forOne = $queries();
        foreach (range(2, 6) as $n) {
            $this->patient("Patient {$n}", [now()->subDays($n), now()->subDays($n + 1)]);
        }

        $this->assertSame($forOne, $queries());
    }
}
