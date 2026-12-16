<?php

namespace Tests\Feature\Scheduling;

use App\Models\NotificationPreference;
use App\Models\PatientNotification;
use App\Models\Subscriber;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\FakesPush;
use Tests\TestCase;

/**
 * X-01 (audit §10b, jobs): the 07:30 morning message and the 20:00 log reminder reach each
 * patient at those times on the patient's own clock. The jobs run every 15 minutes and pick
 * the patients whose local time has just passed the slot, once per local date.
 */
class PatientLocalPushTest extends TestCase
{
    use FakesPush, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fakePush();
        config(['scheduling.timezone' => 'Asia/Riyadh']);
    }

    private function patient(string $phoneZone, ?string $lastLoggedAt = null): Subscriber
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-21 06:00:00', 'UTC'));
        $nutritionist = User::factory()->nutritionist()->create();
        $client = User::factory()->client($nutritionist)->create(['fcm_token' => 'device-'.$phoneZone]);
        $subscriber = Subscriber::factory()->active()->withPlanInForce()->create([
            'nutritionist_id' => $nutritionist->id, 'user_id' => $client->id, 'last_logged_at' => $lastLoggedAt,
        ]);
        NotificationPreference::for($client)->fill(['timezone' => $phoneZone])->save();

        return $subscriber;
    }

    private function runAt(string $utc, string $command): void
    {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
        Artisan::call($command);
    }

    private function sent(Subscriber $subscriber, string $type): int
    {
        return PatientNotification::query()->where('user_id', $subscriber->user_id)->where('type', $type)->count();
    }

    public function test_the_evening_reminder_comes_at_2000_on_the_patients_clock(): void
    {
        $gaza = $this->patient('Asia/Gaza');

        // 17:00Z = 20:00 in Riyadh, 19:00 in Gaza (winter): too early for this patient.
        $this->runAt('2026-11-21 17:00:00', 'notifications:send-log-reminders');
        $this->assertSame(0, $this->sent($gaza, 'log_reminder'));

        // 18:00Z = 20:00 in Gaza.
        $this->runAt('2026-11-21 18:00:00', 'notifications:send-log-reminders');
        $this->assertSame(1, $this->sent($gaza, 'log_reminder'));

        // The next quarter-hour run does not send it again.
        $this->runAt('2026-11-21 18:15:00', 'notifications:send-log-reminders');
        $this->assertSame(1, $this->sent($gaza, 'log_reminder'));
    }

    public function test_a_meal_late_last_night_does_not_count_as_logged_today(): void
    {
        // 23:30 Friday in Gaza; under a Riyadh server that was already Saturday.
        $gaza = $this->patient('Asia/Gaza', lastLoggedAt: '2026-11-20 21:30:00');

        $this->runAt('2026-11-21 18:00:00', 'notifications:send-log-reminders');

        $this->assertSame(1, $this->sent($gaza, 'log_reminder'));
    }

    public function test_a_patient_who_logged_on_their_own_day_gets_no_reminder(): void
    {
        $aden = $this->patient('Asia/Aden', lastLoggedAt: '2026-11-21 09:00:00');

        $this->runAt('2026-11-21 17:00:00', 'notifications:send-log-reminders');

        $this->assertSame(0, $this->sent($aden, 'log_reminder'));
    }

    public function test_the_morning_message_comes_at_0730_on_the_patients_clock(): void
    {
        $aden = $this->patient('Asia/Aden');
        $gaza = $this->patient('Asia/Gaza');

        // 04:30Z = 07:30 in Aden, 06:30 in Gaza.
        $this->runAt('2026-11-22 04:30:00', 'morning:send');
        $this->assertSame([1, 0], [$this->sent($aden, 'morning_message'), $this->sent($gaza, 'morning_message')]);

        // 05:30Z = 07:30 in Gaza; Aden already has today's.
        $this->runAt('2026-11-22 05:30:00', 'morning:send');
        $this->assertSame([1, 1], [$this->sent($aden, 'morning_message'), $this->sent($gaza, 'morning_message')]);
    }

    public function test_a_missed_slot_is_not_sent_hours_later(): void
    {
        $gaza = $this->patient('Asia/Gaza');

        // 23:30 in Gaza: past the three-hour catch-up window of 20:00.
        $this->runAt('2026-11-21 21:30:00', 'notifications:send-log-reminders');

        $this->assertSame(0, $this->sent($gaza, 'log_reminder'));
    }
}
