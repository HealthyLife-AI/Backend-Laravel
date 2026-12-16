<?php

namespace App\Services\Alerts;

use App\Models\Alert;
use App\Models\Subscriber;
use App\Services\Nutrition\CalorieTarget;
use App\Support\ClinicDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * S5-01 / FR-20: the three rule-based proactive alerts, evaluated once
 * per client per scheduled run (see `EvaluateAlerts`).
 *
 * `no_log` and `calories_exceeded` describe an ongoing CONDITION: each
 * run either opens one alert (if none is already open) or resolves the
 * open one (the moment the condition stops holding) — never both, never
 * a second open alert for the same still-true condition. `milestone` is
 * a one-shot event with no "still true" state to resolve; it is instead
 * debounced so a sustained trend doesn't re-fire on every run.
 *
 * Messages are stored as fixed English sentences (a scheduled job has no
 * request locale). The dashboard re-renders them in the viewer's
 * language by matching these exact `sprintf` templates — see
 * `Frontend/.../src/lib/alerts/message.ts`. Changing a template's wording
 * here means updating its pattern there too, or that alert type falls
 * back to showing this English text.
 */
class AlertEvaluationService
{
    public function evaluate(Subscriber $subscriber): void
    {
        $this->evaluateNoLog($subscriber);
        $this->evaluateCaloriesExceeded($subscriber);
        $this->evaluateMilestone($subscriber);
    }

    private function evaluateNoLog(Subscriber $subscriber): void
    {
        // B13: counted from when logging is expected (LoggingClock), not from
        // the epoch: a patient who joined minutes ago, or has no active plan,
        // has not "stopped logging". No plan resolves an open alert.
        if (app(LoggingClock::class)->isStale($subscriber)) {
            $this->openIfNotAlready($subscriber, Alert::TYPE_NO_LOG, sprintf(
                'No meal logged in %d+ days.',
                app(AlertThresholds::class)->noLogDays($subscriber),
            ));
        } else {
            $this->resolveOpen($subscriber, Alert::TYPE_NO_LOG);
        }
    }

    /**
     * Evaluated over the last N FULL calendar days ending YESTERDAY, today
     * deliberately excluded. Today's log total is still accumulating —
     * scoring a half-finished day as "under target" the moment the job
     * runs would be an artifact of when the job runs, not a real signal.
     * A day with no logs at all breaks the streak rather than counting as
     * "not exceeded": nothing was actually measured that day.
     */
    private function evaluateCaloriesExceeded(Subscriber $subscriber): void
    {
        // Item C: the target she approved on the active plan, else the
        // formula. Alerting against a figure she has overridden would
        // flag a client for following exactly what she prescribed.
        $target = CalorieTarget::effective($subscriber);

        if ($target === null) {
            return;
        }

        $streakDays = (int) app(AlertThresholds::class)->for($subscriber)['calorie_exceeded_streak_days'];
        // C / X-01: days are the patient's own; grouped here, not in SQL
        // (DATE() would cut at UTC midnight), over a window of a few days.
        $zone = ClinicDay::zoneFor($subscriber);
        $today = ClinicDay::today($zone);

        $dailyTotals = [];
        DB::table('meal_logs')
            ->join('foods', 'foods.id', '=', 'meal_logs.food_id')
            ->where('meal_logs.subscriber_id', $subscriber->id)
            ->where('meal_logs.logged_at', '<', ClinicDay::startUtc($today->toDateString(), $zone))
            // A small buffer beyond the streak window so a gap just past
            // it doesn't need a second query to confirm the streak ends there.
            ->where('meal_logs.logged_at', '>=', ClinicDay::startUtc($today->subDays($streakDays + 4)->toDateString(), $zone))
            ->select('meal_logs.logged_at', 'meal_logs.quantity_grams', 'foods.calories_per_100g')
            ->get()
            ->each(function ($row) use (&$dailyTotals, $zone) {
                $date = ClinicDay::ymdOf((string) $row->logged_at, $zone);
                $dailyTotals[$date] = ($dailyTotals[$date] ?? 0.0) + (float) $row->quantity_grams / 100 * (float) $row->calories_per_100g;
            });

        $streakHolds = true;
        for ($i = 1; $i <= $streakDays; $i++) {
            $date = $today->subDays($i)->toDateString();
            if (! isset($dailyTotals[$date]) || (float) $dailyTotals[$date] <= $target) {
                $streakHolds = false;
                break;
            }
        }

        if ($streakHolds) {
            $this->openIfNotAlready($subscriber, Alert::TYPE_CALORIES_EXCEEDED, sprintf(
                'Daily calorie target exceeded for %d consecutive days.',
                $streakDays,
            ));
        } else {
            $this->resolveOpen($subscriber, Alert::TYPE_CALORIES_EXCEEDED);
        }
    }

    /**
     * No target weight is stored anywhere in the schema, so "progress
     * toward the goal" is measured as movement, not distance to a number:
     * the change between the earliest and latest reading in the window,
     * signed by the goal's direction. weight_maintenance and
     * health_monitoring have no stored band to measure against and are
     * skipped outright — see config/alerts.php for why that is a real
     * gap, not a silently invented rule.
     */
    private function evaluateMilestone(Subscriber $subscriber): void
    {
        if (! in_array($subscriber->goal, ['weight_loss', 'weight_gain'], true)) {
            return;
        }

        $thresholds = app(AlertThresholds::class)->for($subscriber);
        $windowDays = (int) $thresholds['milestone_window_days'];
        $windowStart = CarbonImmutable::now()->subDays($windowDays);

        $readings = $subscriber->bodyCompositionReadings()
            ->where('recorded_at', '>=', $windowStart->toDateString())
            ->reorder('recorded_at')->orderBy('id')
            ->get(['id', 'recorded_at', 'weight_kg']);

        if ($readings->count() < 2) {
            return;
        }

        $first = (float) $readings->first()->weight_kg;
        $last = (float) $readings->last()->weight_kg;
        $threshold = (float) $thresholds['milestone_weight_change_kg'];

        $achieved = $subscriber->goal === 'weight_loss'
            ? ($first - $last) >= $threshold
            : ($last - $first) >= $threshold;

        if (! $achieved) {
            return;
        }

        // One-shot, debounced rather than open/resolve: a sustained trend
        // would otherwise re-qualify on every single run. Skip if a
        // milestone was already raised within this same window.
        $alreadyRaised = $subscriber->alerts()
            ->ofType(Alert::TYPE_MILESTONE)
            ->where('created_at', '>=', $windowStart)
            ->exists();

        if ($alreadyRaised) {
            return;
        }

        $subscriber->alerts()->create([
            'type' => Alert::TYPE_MILESTONE,
            'message' => sprintf(
                'Milestone: %.1fkg %s over the last %d days.',
                abs($last - $first),
                $subscriber->goal === 'weight_loss' ? 'lost' : 'gained',
                $windowDays,
            ),
        ]);
    }

    private function openIfNotAlready(Subscriber $subscriber, string $type, string $message): void
    {
        $alreadyOpen = $subscriber->alerts()->ofType($type)->open()->exists();

        if (! $alreadyOpen) {
            $subscriber->alerts()->create([
                'type' => $type,
                'severity' => app(AlertSeverity::class)->for($subscriber, $type),
                'message' => $message,
            ]);
        }
    }

    private function resolveOpen(Subscriber $subscriber, string $type): void
    {
        $subscriber->alerts()->ofType($type)->open()->update(['resolved_at' => now()]);
    }
}
