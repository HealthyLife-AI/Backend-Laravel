<?php

namespace App\Services\Today;

use App\Models\Appointment;
use App\Models\MealPlan;
use App\Models\PatientCheckin;
use App\Models\PatientQuickRequest;
use App\Models\PatientWellbeingLog;
use App\Models\Subscriber;
use App\Models\SubscriberMeasurementSchedule;
use App\Services\Posts\PostService;
use App\Services\Wellbeing\WellbeingService;
use App\Support\ArabicCount;
use App\Support\ClinicDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Phase 3, B: "what is my day" for one patient, built ONLY from data the app
 * already holds. No LLM, no calorie or other number from the health file: the
 * meals are names and a part of the day, the reminders are fixed sentences.
 *
 * The motivation line is picked by (subscriber id + day of the year), so it
 * is the same all day for one patient and different between patients.
 *
 * Each text is there twice: in Arabic (`*_ar`, what the installed app reads) and
 * in the language the reader asked for.
 */
class TodaySummary
{
    /** Part of the day for each meal name; the plan stores no clock times. */
    private const MEAL_WINDOWS = [
        'ar' => ['breakfast' => 'الصبح', 'snack' => 'بين الوجبات', 'lunch' => 'الظهر', 'dinner' => 'المساء'],
        'en' => ['breakfast' => 'Morning', 'snack' => 'Between meals', 'lunch' => 'Midday', 'dinner' => 'Evening'],
    ];

    private const MEAL_NAMES = [
        'ar' => ['breakfast' => 'الفطور', 'snack' => 'سناك', 'lunch' => 'الغداء', 'dinner' => 'العشاء'],
        'en' => ['breakfast' => 'Breakfast', 'snack' => 'Snack', 'lunch' => 'Lunch', 'dinner' => 'Dinner'],
    ];

    public function __construct(private readonly PostService $posts, private readonly WellbeingService $wellbeing) {}

    /**
     * @return array{date: string, meals: list<array{name: string, name_ar: string, label: string, window: string}>, activities: list<array{title: string, duration_minutes: int, times_per_day: int}>, reminders: list<array{type: string, text_ar: string, text: string}>, motivation_ar?: string, motivation?: string}
     */
    public function for(Subscriber $subscriber, ?CarbonImmutable $date = null, string $lang = 'ar'): array
    {
        $date ??= ClinicDay::today(ClinicDay::zoneFor($subscriber));
        $plan = $this->activePlan($subscriber, $date);

        $summary = [
            'date' => $date->toDateString(),
            'meals' => $plan === null ? [] : $this->meals($plan, $date, $lang),
            'activities' => $plan === null ? [] : $this->activities($plan),
            'reminders' => $this->reminders($subscriber, $date, $lang),
        ];

        $motivation = $this->motivation($subscriber, $date, 'ar');
        if ($motivation !== null) {
            $summary['motivation_ar'] = $motivation;
            $summary['motivation'] = $lang === 'ar' ? $motivation : ($this->motivation($subscriber, $date, $lang) ?? $motivation);
        }

        return $summary;
    }

    /** The patient's active plan, once it has taken effect (not one that starts later). */
    public function activePlan(Subscriber $subscriber, ?CarbonImmutable $date = null): ?MealPlan
    {
        $zone = ClinicDay::zoneFor($subscriber);
        $date ??= ClinicDay::today($zone);

        /** @var MealPlan|null $plan */
        $plan = $subscriber->mealPlans()->where('status', 'active')->with(['meals', 'activities'])->first();

        if ($plan === null) {
            return null;
        }

        $start = $plan->start_date?->toDateString() ?? ClinicDay::ymdOf($plan->activated_at ?? $plan->created_at, $zone);

        return $start > $date->toDateString() ? null : $plan;
    }

    /** @return list<array{name: string, name_ar: string, label: string, window: string}> */
    private function meals(MealPlan $plan, CarbonImmutable $date, string $lang): array
    {
        // day_index: null = every day; otherwise 0 = Monday .. 6 = Sunday.
        $dayIndex = $date->isoWeekday() - 1;

        return $plan->meals
            ->filter(fn ($meal) => $meal->day_index === null || (int) $meal->day_index === $dayIndex)
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->map(fn ($meal) => [
                'name' => $meal->name,
                'name_ar' => self::MEAL_NAMES['ar'][$meal->name] ?? $meal->name,
                'label' => self::MEAL_NAMES[$lang][$meal->name] ?? $meal->name,
                'window' => self::MEAL_WINDOWS[$lang][$meal->name] ?? '',
            ])
            ->values()
            ->all();
    }

    /** @return list<array{title: string, duration_minutes: int, times_per_day: int}> */
    private function activities(MealPlan $plan): array
    {
        return $plan->activities
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->map(fn ($activity) => [
                'title' => $activity->title,
                'duration_minutes' => (int) $activity->duration_minutes,
                'times_per_day' => (int) $activity->times_per_day,
            ])
            ->values()
            ->all();
    }

    /** @return list<array{type: string, text_ar: string, text: string}> */
    private function reminders(Subscriber $subscriber, CarbonImmutable $date, string $lang): array
    {
        $today = $date->toDateString();
        $reminders = [];
        $add = function (string $type, string $ar, string $en) use (&$reminders, $lang) {
            $reminders[] = ['type' => $type, 'text_ar' => $ar, 'text' => $lang === 'en' ? $en : $ar];
        };

        $schedule = SubscriberMeasurementSchedule::query()->where('subscriber_id', $subscriber->id)->first();
        if ($schedule !== null && $schedule->next_due_on->toDateString() <= $today) {
            $schedule->next_due_on->toDateString() === $today
                ? $add('measurement', 'اليوم موعد قياساتك الجسدية.', 'Your body measurements are due today.')
                : $add('measurement', 'قياساتك الجسدية متأخرة، سجّلها لما تقدر.', 'Your body measurements are overdue. Add them when you can.');
        }

        if (PatientCheckin::query()->where('subscriber_id', $subscriber->id)->where('status', PatientCheckin::STATUS_PENDING)->exists()) {
            $add('checkin', 'عندك استبيان قصير من أخصائيتك.', 'You have a short questionnaire from your nutritionist.');
        }

        if (PatientQuickRequest::query()->where('subscriber_id', $subscriber->id)
            ->where('status', PatientQuickRequest::STATUS_ANSWERED)->whereNull('response_seen_at')->exists()) {
            $add('quick_request', 'وصلك رد من أخصائيتك على طلبك.', 'Your nutritionist replied to your request.');
        }

        // X-01: "today at 18:00" on the patient's own clock.
        $zone = ClinicDay::zoneFor($subscriber);
        $appointment = Appointment::query()->where('subscriber_id', $subscriber->id)->where('status', 'booked')
            ->whereBetween('starts_at', [ClinicDay::startUtc($today, $zone), ClinicDay::endUtc($today, $zone)])
            ->orderBy('starts_at')->first();
        if ($appointment !== null) {
            $time = $appointment->starts_at->setTimezone($zone)->format('H:i');
            $add('appointment', "عندك موعد مع أخصائيتك اليوم الساعة {$time}.", "You have an appointment with your nutritionist today at {$time}.");
        }

        $unread = $this->posts->unreadCount($subscriber);
        if ($unread > 0) {
            $add('posts', 'عندك '.ArabicCount::newTips($unread).' من أخصائيتك.', 'You have '.$unread.' new '.Str::plural('tip', $unread).' from your nutritionist.');
        }

        // Phase 4, C5: "how did you sleep?", one reminder, until last night is logged. Only for a
        // patient who has used the log in the last 14 days: new users are not nagged.
        if ($this->wellbeing->find($subscriber, $today) === null && $this->wellbeing->loggedWithin($subscriber, PatientWellbeingLog::SUMMARY_DAYS, $date)) {
            $add('wellbeing', 'كيف كان نومك مبارح؟', 'How did you sleep last night?');
        }

        return $reminders;
    }

    private function motivation(Subscriber $subscriber, CarbonImmutable $date, string $lang): ?string
    {
        $lines = array_values((array) config($lang === 'en' ? 'motivation.lines_en' : 'motivation.lines'));

        if ($lines === []) {
            return null;
        }

        return $lines[($subscriber->id + $date->dayOfYear) % count($lines)];
    }
}
