<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Makes the three scheduled jobs run without anyone setting up a cron.
 *
 * Each job has a "slot" — the most recent time it should have run
 * (06:00 daily, 20:00 daily, Monday 07:00) in `scheduling.timezone`. A job
 * is overdue when its last recorded run is older than that slot. Commands
 * record their own runs (`markRan`), so whether a run came from the real
 * cron or from here, the other path sees it and doesn't repeat it.
 *
 * `runOverdue()` is called after the response of any API request
 * (`RunOverdueScheduledTasks` middleware), throttled to one check a
 * minute and serialized by a lock, so a burst of requests runs each
 * overdue job once.
 *
 * Catch-up rules per job:
 * - alerts / weekly summaries / measurements: run late rather than never —
 *   all idempotent (alerts don't duplicate an open one; a week's summary is
 *   replaced, not appended; a measurement reminder is sent once per due
 *   date, whenever the job first runs on or after it).
 * - the morning message (07:30) and log reminders (20:00), X-01: due every
 *   quarter hour; each run sends to the patients whose OWN clock passed the
 *   slot less than 3 hours ago, once per local date. A reminder about "today"
 *   pushed at 3am (because that's when the first request came in) would
 *   be wrong, so a missed evening is skipped instead.
 */
class SelfScheduler
{
    /** Tasks that run every 15 minutes; the command itself decides, per patient's zone, who is due. */
    public const QUARTER_HOURLY = ['reminders', 'morning'];

    /** @var array<string, string> task key => artisan command */
    public const TASKS = [
        'alerts' => 'alerts:evaluate',
        'reminders' => 'notifications:send-log-reminders',
        'summaries' => 'ai-summaries:generate-weekly',
        'measurements' => 'measurements:remind',
        'checkins' => 'checkins:open',
        'morning' => 'morning:send',
    ];

    public function markRan(string $task): void
    {
        Cache::forever($this->key($task), CarbonImmutable::now()->toIso8601String());
    }

    /**
     * What a task's last run did (counts), kept next to its run marker in
     * the shared cache store. Written from wherever the command ran (cron
     * container, request, console), so `GET /system/scheduler-status` and
     * the admin overview can prove the morning job ran without anyone
     * reading a container's log file.
     *
     * @param  array<string, int>  $counts
     */
    public function recordResult(string $task, array $counts): void
    {
        Cache::forever($this->key($task).':result', ['ran_at' => CarbonImmutable::now()->toIso8601String()] + $counts);
    }

    /** @return array<string, int|string>|null */
    public function lastResult(string $task): ?array
    {
        return Cache::get($this->key($task).':result');
    }

    public function lastRan(string $task): ?CarbonImmutable
    {
        $value = Cache::get($this->key($task));

        return $value === null ? null : CarbonImmutable::parse($value);
    }

    /** @return list<string> task keys overdue right now */
    public function overdue(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return array_values(array_filter(
            array_keys(self::TASKS),
            fn (string $task) => $this->isDue($task, $now),
        ));
    }

    public function isDue(string $task, CarbonImmutable $now): bool
    {
        $slot = $this->latestSlot($task, $now);
        $last = $this->lastRan($task);

        if ($last !== null && $last->greaterThanOrEqualTo($slot)) {
            return false;
        }

        return true;
    }

    /** The most recent moment (UTC) this task was scheduled for, at or before `$now`. */
    public function latestSlot(string $task, CarbonImmutable $now): CarbonImmutable
    {
        // X-01: these two run every 15 minutes and pick, per patient, whose local slot has just passed.
        if (in_array($task, self::QUARTER_HOURLY, true)) {
            return $now->utc()->setTime($now->utc()->hour, intdiv($now->utc()->minute, 15) * 15);
        }

        $local = $now->setTimezone(config('scheduling.timezone'));

        $slot = match ($task) {
            'alerts' => $local->setTime(6, 0),
            'summaries' => $local->startOfWeek(CarbonImmutable::MONDAY)->setTime(7, 0),
            'measurements', 'checkins' => $local->setTime(9, 0),
        };

        if ($slot->greaterThan($local)) {
            $slot = $task === 'summaries' ? $slot->subWeek() : $slot->subDay();
        }

        return $slot->utc();
    }

    /**
     * Runs every overdue task. Returns the keys it ran. Safe to call on
     * every request: bails after one cache read when checked within the
     * last minute, and never runs two catch-ups at once.
     *
     * @return list<string>
     */
    public function runOverdue(): array
    {
        if (! Cache::add('self-scheduler:throttle', 1, 60)) {
            return [];
        }

        $due = $this->overdue();
        if ($due === []) {
            return [];
        }

        $lock = Cache::lock('self-scheduler:running', 1800);
        if (! $lock->get()) {
            return [];
        }

        $ran = [];

        // Audit BE-01: this runs inside an API request (after its response), so
        // Auth::user() is still the caller and NutritionistScope would narrow
        // every bulk job to THAT clinic, while the task is marked done for all.
        // Real cron has nobody logged in; run these the same way, then put the
        // caller back.
        $caller = Auth::user();
        Auth::forgetUser();

        try {
            // The summaries job makes one LLM call per active client; this
            // runs after the response is sent, so it must not be cut off
            // by the request time limit or the client disconnecting.
            @set_time_limit(0);
            ignore_user_abort(true);

            // Re-check under the lock: another process may have just run it.
            foreach ($this->overdue() as $task) {
                try {
                    Artisan::call(self::TASKS[$task]);
                } catch (\Throwable $e) {
                    report($e);
                } finally {
                    // Marked even on failure, so a broken job is retried
                    // at its next slot rather than on every request.
                    $this->markRan($task);
                    $ran[] = $task;
                }
            }
        } finally {
            $lock->release();

            if ($caller !== null) {
                Auth::setUser($caller);
            }
        }

        return $ran;
    }

    private function key(string $task): string
    {
        return "self-scheduler:last-run:{$task}";
    }
}
