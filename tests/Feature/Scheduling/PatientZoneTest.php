<?php

namespace Tests\Feature\Scheduling;

use App\Models\NotificationPreference;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\ClinicDay;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * X-01 (audit §10b): whose zone cuts a patient's day. The nutritionist's override for the
 * patient, then the patient's phone zone, then the clinic zone, then SCHEDULE_TIMEZONE.
 */
class PatientZoneTest extends TestCase
{
    use RefreshDatabase;

    private User $nutritionist;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['scheduling.timezone' => 'Asia/Riyadh']);

        $this->nutritionist = User::factory()->nutritionist()->create();
        $patient = User::factory()->client($this->nutritionist)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $patient->id]);
    }

    private function phoneZone(string $zone): void
    {
        NotificationPreference::for($this->subscriber->user)->update(['timezone' => $zone]);
    }

    public function test_with_nothing_set_it_is_the_server_zone(): void
    {
        $this->assertSame('Asia/Riyadh', ClinicDay::zoneFor($this->subscriber));
    }

    public function test_the_clinic_zone_comes_before_the_server_zone(): void
    {
        $this->nutritionist->forceFill(['timezone' => 'Asia/Gaza'])->save();

        $this->assertSame('Asia/Gaza', ClinicDay::zoneFor($this->subscriber->fresh()));
    }

    public function test_the_phone_zone_comes_before_the_clinic_zone(): void
    {
        $this->nutritionist->forceFill(['timezone' => 'Asia/Gaza'])->save();
        $this->phoneZone('Asia/Aden');

        $this->assertSame('Asia/Aden', ClinicDay::zoneFor($this->subscriber->fresh()));
    }

    public function test_the_nutritionists_override_comes_first(): void
    {
        $this->phoneZone('Asia/Aden');
        $this->subscriber->forceFill(['timezone' => 'Asia/Kuwait'])->save();

        $this->assertSame('Asia/Kuwait', ClinicDay::zoneFor($this->subscriber->fresh()));
    }

    public function test_an_unknown_zone_is_skipped(): void
    {
        $this->nutritionist->forceFill(['timezone' => 'Asia/Gaza'])->save();
        $this->phoneZone('Mars/Olympus');

        $this->assertSame('Asia/Gaza', ClinicDay::zoneFor($this->subscriber->fresh()));
    }

    public function test_day_helpers_cut_the_day_in_the_zone_given(): void
    {
        // 2026-11-20 21:30Z is 23:30 Friday in Gaza (UTC+2) and 00:30 Saturday in Aden (UTC+3).
        $at = '2026-11-20 21:30:00';

        $this->assertSame('2026-11-20', ClinicDay::ymdOf($at, 'Asia/Gaza'));
        $this->assertSame('2026-11-21', ClinicDay::ymdOf($at, 'Asia/Aden'));
        $this->assertSame('2026-11-19 22:00:00', ClinicDay::startUtc('2026-11-20', 'Asia/Gaza'));
        $this->assertSame('2026-11-20 21:59:59', ClinicDay::endUtc('2026-11-20', 'Asia/Gaza'));
        $this->assertSame('2026-11-21', ClinicDay::ymdOf($at), 'without a zone it stays the server zone (Riyadh, UTC+3)');
    }
}
