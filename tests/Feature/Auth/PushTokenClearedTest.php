<?php

namespace Tests\Feature\Auth;

use App\Models\Subscriber;
use App\Models\User;
use App\Services\Auth\RefreshTokenService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * BE-10: when sessions end, the device token goes with them, so a lost or shared phone
 * stops getting health pushes. The app registers its token again on every start and sign-in.
 */
class PushTokenClearedTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private User $patient;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->nutritionist = User::factory()->nutritionist()->create();
        $this->patient = User::factory()->client($this->nutritionist)->create(['fcm_token' => 'old-device-token']);
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $this->patient->id]);
    }

    private function signedInDevice(): string
    {
        return app(RefreshTokenService::class)->issue($this->patient, Request::create('/'))['plain'];
    }

    public function test_a_credential_reset_by_the_nutritionist_clears_the_token(): void
    {
        $this->postJson("/api/v1/clients/{$this->subscriber->id}/reset-password", [], $this->bearerFor($this->nutritionist))->assertOk();

        $this->assertNull($this->patient->fresh()->fcm_token);
    }

    public function test_archiving_the_patient_clears_the_token(): void
    {
        $this->postJson("/api/v1/clients/{$this->subscriber->id}/archive", [], $this->bearerFor($this->nutritionist))->assertSuccessful();

        $this->assertNull($this->patient->fresh()->fcm_token);
    }

    public function test_logging_out_of_the_last_session_clears_the_token(): void
    {
        $device = $this->signedInDevice();

        $this->postJson('/api/v1/auth/logout', ['refresh_token' => $device])->assertOk();

        $this->assertNull($this->patient->fresh()->fcm_token);
    }

    public function test_logging_out_while_another_device_is_signed_in_keeps_the_token(): void
    {
        $device = $this->signedInDevice();
        $this->signedInDevice();

        $this->postJson('/api/v1/auth/logout', ['refresh_token' => $device])->assertOk();

        $this->assertSame('old-device-token', $this->patient->fresh()->fcm_token);
    }

    public function test_changing_ones_own_password_keeps_the_token_of_the_device_that_stays_signed_in(): void
    {
        $this->patient->forceFill(['password' => 'Current-pass-123'])->save();

        $this->putJson('/api/v1/me/password', [
            'current_password' => 'Current-pass-123',
            'password' => 'A-new-pass-4567',
            'password_confirmation' => 'A-new-pass-4567',
        ], $this->bearerFor($this->patient))->assertOk();

        $this->assertSame('old-device-token', $this->patient->fresh()->fcm_token);
    }
}
