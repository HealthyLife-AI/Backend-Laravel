<?php

namespace App\Console\Commands\Notifications;

use App\Models\PatientNotification;
use App\Models\Subscriber;
use App\Services\Alerts\LoggingClock;
use App\Services\Notifications\FcmPushService;
use App\Services\Notifications\NotificationService;
use App\Services\Scheduling\SelfScheduler;
use App\Support\ClinicDay;
use Illuminate\Console\Command;

/**
 * S5-06 / FR-22: "push notifications remind the client to log."
 *
 * Distinct from S5-01's `no_log` ALERT (which tells the NUTRITIONIST
 * after 3 quiet days) — this reminds the CLIENT, same day, using the
 * dashboard's own existing definition of "not logged today"
 * (`last_logged_at` null or before today's start — see
 * `DashboardController`), so the two features can't disagree about what
 * "hasn't logged" means.
 *
 * One client's send failing (no token, FCM unreachable, malformed
 * credentials) must not stop the rest — same principle as
 * `EvaluateAlerts` and the weekly-summary job (S5-05).
 */
class SendLogReminders extends Command
{
    /** Local time of the reminder, and how late a run may still send it (a missed evening is skipped). */
    public const SLOT = '20:00';

    public const WINDOW_MINUTES = 180;

    protected $signature = 'notifications:send-log-reminders';

    protected $description = 'Push a reminder to every active client who has not logged today (FR-22)';

    public function handle(FcmPushService $fcm, NotificationService $notifications): int
    {
        // Recorded up front: a reminder must never be pushed twice for the
        // same evening, even if this run stops partway.
        app(SelfScheduler::class)->markRan('reminders');

        if (! $fcm->isConfigured()) {
            $this->info('Firebase is not configured — skipping (rule-based fallback: no push, no error).');

            return self::SUCCESS;
        }

        $clock = app(LoggingClock::class);

        // lazy(), not get() — see EvaluateAlerts's identical note. ->with
        // ('user') still eager-loads per page (default 1000 rows), so this
        // stays free of the N+1 that dropping the eager load would cause.
        $total = 0;
        $queued = 0;
        $failed = 0;

        // The in-app rows are written in this loop; the FCM sends are queued in chunks when it ends.
        $notifications->batchPushes(function () use ($notifications, $clock, &$total, &$queued, &$failed): void {
            Subscriber::active()
                ->whereHas('user', fn ($query) => $query->whereNotNull('fcm_token'))
                ->with('user')
                ->lazy()
                ->each(function (Subscriber $subscriber) use ($notifications, $clock, &$total, &$queued, &$failed): void {
                    // X-01: 20:00 on the patient's own clock (run every 15 minutes), once per local date.
                    $zone = ClinicDay::zoneFor($subscriber);
                    $date = ClinicDay::slotDate($zone, self::SLOT, self::WINDOW_MINUTES);
                    $key = "log_reminder:{$subscriber->id}:{$date}";

                    if ($date === null
                        || ($subscriber->last_logged_at !== null && $subscriber->last_logged_at >= ClinicDay::startUtc($date, $zone))
                        || PatientNotification::query()->where('user_id', $subscriber->user_id)->where('dedupe_key', $key)->exists()) {
                        return;
                    }

                    // B13: nothing to remind about without an active plan in force today.
                    if ($clock->start($subscriber) === null) {
                        return;
                    }

                    $total++;

                    try {
                        // Through the notification center: it lands in the inbox in the
                        // patient's language, and quiet hours / the meals toggle decide
                        // whether it is pushed.
                        $row = $notifications->notify($subscriber->user, 'meals', 'log_reminder', [], $key);

                        // Inside the batch the send is queued: a row with no skip reason is one that will be pushed.
                        if ($row->push_skipped === null) {
                            $queued++;
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        report($e);
                        $this->error("Reminder failed for subscriber {$subscriber->id}: {$e->getMessage()}");
                    }
                });
        });

        $this->info(sprintf('Queued %d reminder push(es), %d failure(s), out of %d client(s) with a registered device.', $queued, $failed, $total));

        return self::SUCCESS;
    }
}
