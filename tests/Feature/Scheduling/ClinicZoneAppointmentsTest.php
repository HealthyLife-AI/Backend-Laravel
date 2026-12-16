<?php

namespace Tests\Feature\Scheduling;

use App\Models\Appointment;
use App\Models\Subscriber;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\Concerns\FakesPush;
use Tests\TestCase;

/**
 * X-01 (audit §10b, appointments): a nutritionist's availability is in HER clinic zone. A
 * Kuwait clinic (UTC+3) on a Hebron server (UTC+2 in winter) who opens 09:00-10:00 offers a
 * first slot at 06:00Z, and every response names the zone the times are in.
 */
class ClinicZoneAppointmentsTest extends TestCase
{
    use AuthenticatesForApi, FakesPush, RefreshDatabase;

    private User $nutritionist;

    private Subscriber $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fakePush();
        config(['scheduling.timezone' => 'Asia/Hebron']);
        // Sunday 2026-11-15, 08:00 UTC.
        $this->travelTo(CarbonImmutable::parse('2026-11-15 08:00', 'UTC'));

        $this->nutritionist = User::factory()->nutritionist()->create();
        $this->nutritionist->forceFill(['timezone' => 'Asia/Kuwait'])->save();
        $this->patient = Subscriber::factory()->active()->forNutritionist($this->nutritionist)->create();

        $this->putJson('/api/v1/me/availability', [
            'windows' => [['weekday' => 1, 'start' => '09:00', 'end' => '10:00']],
            'days_off' => [],
            'meeting_link' => null,
        ], $this->bearer($this->nutritionist))->assertOk()->assertJsonPath('timezone', 'Asia/Kuwait');
    }

    protected function tearDown(): void
    {
        JWT::$timestamp = null;
        parent::tearDown();
    }

    private function bearer(User $user): array
    {
        JWT::$timestamp = now()->timestamp;

        return $this->bearerFor($user);
    }

    public function test_slots_are_read_in_the_clinic_zone(): void
    {
        $response = $this->getJson('/api/v1/me/appointments/slots?type='.array_key_first(Appointment::DURATIONS), $this->bearer($this->patient->user))
            ->assertOk()->assertJsonPath('timezone', 'Asia/Kuwait');

        $first = CarbonImmutable::parse($response->json('days.0.times.0'));
        $this->assertSame('2026-11-16 06:00', $first->utc()->format('Y-m-d H:i'), '09:00 in Kuwait');
        $this->assertSame('+03:00', $first->format('P'), 'the time carries the clinic offset');
    }

    public function test_a_booked_appointment_is_shown_in_the_clinic_zone(): void
    {
        $slot = $this->getJson('/api/v1/me/appointments/slots?type='.array_key_first(Appointment::DURATIONS), $this->bearer($this->patient->user))->json('days.0.times.0');
        $this->postJson('/api/v1/me/appointments', ['type' => array_key_first(Appointment::DURATIONS), 'channel' => 'phone', 'starts_at' => $slot], $this->bearer($this->patient->user))
            ->assertCreated()->assertJsonPath('starts_at', '2026-11-16T09:00:00+03:00');
    }
}
