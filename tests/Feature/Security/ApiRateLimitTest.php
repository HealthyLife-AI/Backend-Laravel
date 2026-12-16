<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * FE-16: one patient page on the dashboard makes about 26 API calls, so a
 * nutritionist going through a few patients a minute hit the shared limit
 * and saw empty screens. Nutritionists get their own, higher limit; patients
 * and everyone else keep the default.
 */
class ApiRateLimitTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['rate_limits.api_per_minute' => 2, 'rate_limits.nutritionist_api_per_minute' => 4]);
    }

    public function test_a_nutritionist_gets_the_nutritionist_limit_then_429(): void
    {
        $token = $this->bearerFor(User::factory()->nutritionist()->create());

        foreach (range(1, 4) as $ignored) {
            $this->getJson('/api/v1/auth/me', $token)->assertOk();
        }

        $this->getJson('/api/v1/auth/me', $token)->assertTooManyRequests();
    }

    public function test_a_patient_keeps_the_default_limit_then_429(): void
    {
        $token = $this->bearerFor(User::factory()->client()->create());

        foreach (range(1, 2) as $ignored) {
            $this->getJson('/api/v1/auth/me', $token)->assertOk();
        }

        $this->getJson('/api/v1/auth/me', $token)->assertTooManyRequests();
    }

    public function test_the_shipped_limits_are_120_and_600_a_minute(): void
    {
        $config = require base_path('config/rate_limits.php');

        $this->assertSame(120, $config['api_per_minute']);
        $this->assertSame(600, $config['nutritionist_api_per_minute']);
    }
}
