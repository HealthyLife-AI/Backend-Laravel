<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * FE-01 (audit): the server records which terms version a nutritionist accepted when they
 * signed up, and when. Optional, so older dashboards keep registering.
 */
class TermsAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:00:00', 'UTC'));
    }

    private function register(array $extra = []): void
    {
        $this->postJson('/api/v1/auth/register', $extra + [
            'name' => 'Jane Nutri', 'email' => 'jane@example.com', 'password' => 'Passw0rd!', 'password_confirmation' => 'Passw0rd!',
        ])->assertCreated();
    }

    public function test_registering_records_the_accepted_terms_version_and_time(): void
    {
        $this->register(['terms_version' => '2026-12-16']);

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('2026-12-16', $user->terms_version);
        $this->assertSame('2026-12-16 09:00:00', $user->terms_accepted_at?->utc()->format('Y-m-d H:i:s'));
    }

    public function test_an_older_dashboard_without_the_field_still_registers(): void
    {
        $this->register();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertNull($user->terms_version);
        $this->assertNull($user->terms_accepted_at);
    }

    public function test_a_malformed_version_is_refused(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Jane Nutri', 'email' => 'jane@example.com', 'password' => 'Passw0rd!', 'password_confirmation' => 'Passw0rd!',
            'terms_version' => 'latest',
        ])->assertUnprocessable()->assertJsonValidationErrors('terms_version');
    }

    public function test_a_google_sign_up_records_it_too(): void
    {
        config(['services.google.client_id' => 'test-client-id.apps.googleusercontent.com']);
        Http::fake([
            'oauth2.googleapis.com/tokeninfo*' => Http::response(['aud' => 'test-client-id.apps.googleusercontent.com', 'sub' => '1', 'email' => 'amal@example.com', 'email_verified' => 'true', 'expires_in' => 3000]),
            'www.googleapis.com/oauth2/v3/userinfo' => Http::response(['sub' => '1', 'name' => 'Dr. Amal', 'email' => 'amal@example.com']),
        ]);

        $this->postJson('/api/v1/auth/google', ['access_token' => 'ya29.valid', 'terms_version' => '2026-12-16'])->assertOk();

        $this->assertSame('2026-12-16', User::where('email', 'amal@example.com')->value('terms_version'));
    }
}
