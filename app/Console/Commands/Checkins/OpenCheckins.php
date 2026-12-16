<?php

namespace App\Console\Commands\Checkins;

use App\Models\SubscriberCheckinSetting;
use App\Services\Checkins\CheckinService;
use App\Services\Notifications\NotificationService;
use App\Services\Scheduling\SelfScheduler;
use App\Support\ClinicDay;
use Illuminate\Console\Command;

/**
 * Phase 2, A4: the daily check-in job (09:00 clinic time).
 *
 * Closes pending check-ins older than the limit as expired (no alert), then,
 * for every active patient whose schedule is due, opens the check-in for that
 * due date (once: a second run is a no-op), sends ONE generic push, and moves
 * the next due date on by the interval. One patient failing never stops the rest.
 */
class OpenCheckins extends Command
{
    public const SLOT = '09:00';

    public const WINDOW_MINUTES = 13 * 60;

    protected $signature = 'checkins:open';

    protected $description = 'Open due periodic check-ins, push the patient once, and expire old pending ones (Phase 2, A)';

    public function handle(CheckinService $checkins, NotificationService $notifications): int
    {
        // Recorded up front, like the other daily jobs: never twice for one slot.
        app(SelfScheduler::class)->markRan('checkins');

        $expired = $checkins->expireOld();
        $opened = 0;
        $failures = 0;

        $notifications->batchPushes(function () use ($checkins, &$opened, &$failures): void {
            SubscriberCheckinSetting::query()
                ->whereNotNull('interval_days')
                ->whereHas('subscriber', fn ($q) => $q->active())
                ->with(['subscriber.user'])
                ->orderBy('id')
                ->lazyById(200)
                ->each(function (SubscriberCheckinSetting $setting) use ($checkins, &$opened, &$failures): void {
                    try {
                        // X-01: from 09:00 on the patient's own clock (run every 15 minutes), on their own date.
                        $today = ClinicDay::slotDate(ClinicDay::zoneFor($setting->subscriber), self::SLOT, self::WINDOW_MINUTES);
                        if ($today !== null && $checkins->openIfDue($setting->subscriber, $setting, $today) !== null) {
                            $opened++;
                        }
                    } catch (\Throwable $e) {
                        $failures++;
                        report($e);
                        $this->error("Check-in failed for subscriber {$setting->subscriber_id}: {$e->getMessage()}");
                    }
                });
        });

        app(SelfScheduler::class)->recordResult('checkins', ['opened' => $opened, 'expired' => $expired, 'failures' => $failures]);
        $this->info("{$opened} check-in(s) opened, {$expired} expired, {$failures} failure(s).");

        return self::SUCCESS;
    }
}
