<?php

namespace Tests\Feature\Scheduling;

use App\Models\NotificationPreference;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * X-01 (audit §10b): the nutritionist sets her clinic zone in settings, and may override
 * one patient's zone; both are optional, and an unset one falls through to the next.
 */
class SetZonesTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['scheduling.timezone' => 'Asia/Hebron']);

        $this->nutritionist = User::factory()->nutritionist()->create();
        $patient = User::factory()->client($this->nutritionist)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $patient->id]);
    }

    public function test_the_nutritionist_sets_and_clears_her_clinic_zone(): void
    {
        $this->putJson('/api/v1/me/nutritionist-profile', ['timezone' => 'Asia/Kuwait'], $this->bearerFor($this->nutritionist))
            ->assertOk()->assertJsonPath('timezone', 'Asia/Kuwait');
        $this->assertSame('Asia/Kuwait', $this->nutritionist->fresh()->timezone);

        // A profile edit without the field leaves it alone; null clears it.
        $this->putJson('/api/v1/me/nutritionist-profile', ['bio' => 'x'], $this->bearerFor($this->nutritionist))
            ->assertOk()->assertJsonPath('timezone', 'Asia/Kuwait');
        $this->putJson('/api/v1/me/nutritionist-profile', ['timezone' => null], $this->bearerFor($this->nutritionist))
            ->assertOk()->assertJsonPath('timezone', null);
    }

    public function test_an_unknown_zone_is_refused(): void
    {
        $this->putJson('/api/v1/me/nutritionist-profile', ['timezone' => 'Mars/Olympus'], $this->bearerFor($this->nutritionist))
            ->assertUnprocessable()->assertJsonValidationErrors('timezone');
        $this->putJson("/api/v1/clients/{$this->subscriber->id}/timezone", ['timezone' => 'GMT+3'], $this->bearerFor($this->nutritionist))
            ->assertUnprocessable()->assertJsonValidationErrors('timezone');
    }

    public function test_the_patient_zone_shows_each_source_and_the_one_in_use(): void
    {
        NotificationPreference::for($this->subscriber->user)->update(['timezone' => 'Asia/Aden']);
        $this->nutritionist->forceFill(['timezone' => 'Asia/Gaza'])->save();

        $this->getJson("/api/v1/clients/{$this->subscriber->id}/timezone", $this->bearerFor($this->nutritionist))
            ->assertOk()->assertExactJson([
                'timezone' => null, 'phone_timezone' => 'Asia/Aden', 'clinic_timezone' => 'Asia/Gaza', 'effective_timezone' => 'Asia/Aden',
            ]);

        $this->putJson("/api/v1/clients/{$this->subscriber->id}/timezone", ['timezone' => 'Asia/Kuwait'], $this->bearerFor($this->nutritionist))
            ->assertOk()->assertJsonPath('timezone', 'Asia/Kuwait')->assertJsonPath('effective_timezone', 'Asia/Kuwait');

        $this->putJson("/api/v1/clients/{$this->subscriber->id}/timezone", ['timezone' => null], $this->bearerFor($this->nutritionist))
            ->assertOk()->assertJsonPath('timezone', null)->assertJsonPath('effective_timezone', 'Asia/Aden');
    }

    public function test_another_nutritionists_patient_is_not_found(): void
    {
        $other = User::factory()->nutritionist()->create();

        $this->getJson("/api/v1/clients/{$this->subscriber->id}/timezone", $this->bearerFor($other))->assertNotFound();
        $this->putJson("/api/v1/clients/{$this->subscriber->id}/timezone", ['timezone' => 'Asia/Kuwait'], $this->bearerFor($other))->assertNotFound();
        $this->assertNull($this->subscriber->fresh()->timezone);
    }

    public function test_the_patient_cannot_set_it(): void
    {
        $this->putJson("/api/v1/clients/{$this->subscriber->id}/timezone", ['timezone' => 'Asia/Kuwait'], $this->bearerFor($this->subscriber->user))
            ->assertForbidden();
    }
}
