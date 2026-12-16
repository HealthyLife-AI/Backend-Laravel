<?php

namespace Tests\Feature\Scheduling;

use App\Models\NotificationPreference;
use App\Models\PatientCheckin;
use App\Models\PatientNotification;
use App\Models\Subscriber;
use App\Models\SubscriberCheckinSetting;
use App\Models\SubscriberMeasurementSchedule;
use App\Models\User;
use App\Services\Measurements\MeasurementScheduleService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\FakesPush;
use Tests\TestCase;

/**
 * X-01 (audit §10b, jobs): the 09:00 measurement reminder and check-in reach the patient at
 * 09:00 on their own clock, on their own due date. The jobs run every 15 minutes.
 */
class PatientLocalJobsTest extends TestCase
{
    use FakesPush, RefreshDatabase;

    private Subscriber $gaza;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fakePush();
        // Server in Riyadh; the patient's phone is in Gaza (UTC+2 in winter, one hour behind).
        config(['scheduling.timezone' => 'Asia/Riyadh']);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));

        $nutritionist = User::factory()->nutritionist()->create();
        $client = User::factory()->client($nutritionist)->create(['fcm_token' => 'device']);
        $this->gaza = Subscriber::factory()->active()->withPlanInForce()->create(['nutritionist_id' => $nutritionist->id, 'user_id' => $client->id]);
        NotificationPreference::for($client)->fill(['timezone' => 'Asia/Gaza'])->save();
    }

    private function runAt(string $utc, string $command): void
    {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
        Artisan::call($command);
    }

    public function test_the_measurement_reminder_comes_at_0900_gaza_time(): void
    {
        SubscriberMeasurementSchedule::create(['subscriber_id' => $this->gaza->id, 'interval_days' => 14, 'next_due_on' => '2026-11-21']);

        // 06:00Z = 09:00 Riyadh, 08:00 Gaza.
        $this->runAt('2026-11-21 06:00:00', 'measurements:remind');
        $this->assertFalse(PatientNotification::where('type', 'measurement_due')->exists(), 'sent at 08:00 Gaza time');

        // 07:00Z = 09:00 Gaza.
        $this->runAt('2026-11-21 07:00:00', 'measurements:remind');
        $this->assertSame(1, PatientNotification::where('type', 'measurement_due')->count());

        $this->runAt('2026-11-21 07:15:00', 'measurements:remind');
        $this->assertSame(1, PatientNotification::where('type', 'measurement_due')->count());
    }

    public function test_the_overdue_count_is_in_patient_days(): void
    {
        $schedule = SubscriberMeasurementSchedule::create(['subscriber_id' => $this->gaza->id, 'interval_days' => 14, 'next_due_on' => '2026-11-18']);

        // 21:30Z on the 20th: already the 21st in Riyadh, still the 20th in Gaza.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:30:00', 'UTC'));

        $this->assertSame(2, app(MeasurementScheduleService::class)->daysOverdue($schedule->fresh()));
    }

    public function test_the_check_in_opens_at_0900_gaza_time(): void
    {
        SubscriberCheckinSetting::create(['subscriber_id' => $this->gaza->id, 'interval_days' => 7, 'next_due_on' => '2026-11-21']);

        $this->runAt('2026-11-21 06:00:00', 'checkins:open');
        $this->assertFalse(PatientCheckin::query()->exists(), 'opened at 08:00 Gaza time');

        $this->runAt('2026-11-21 07:00:00', 'checkins:open');
        $this->assertSame('2026-11-21', PatientCheckin::query()->value('due_on')?->toDateString() ?? PatientCheckin::query()->value('due_on'));
        $this->assertSame('2026-11-28', SubscriberCheckinSetting::first()->next_due_on->toDateString());
    }
}
