<?php

namespace App\Services\AiSummaries;

use App\Exceptions\Ai\AiGenerationException;
use App\Models\AiSummary;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Adherence\AdherenceService;
use App\Services\Ai\OpenAiCompatibleClient;
use App\Support\ArabicCount;
use App\Support\ClinicDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * S5-03/S5-04/S5-05 / FR-21: the natural-language weekly summary.
 *
 * Reuses `OpenAiCompatibleClient` — the provider client, JSON-mode
 * request shape, and fail-closed exception contract already exist from
 * Sprint 3's AI draft feature (S3-06). This is a new PROMPT over that
 * same client, not a new integration: the scope here is the payload
 * (this week's adherence, alerts, and progress) and the validation of a
 * different shape of output (one sentence of prose, not a structured
 * meal plan).
 *
 * BR-6's rule — "clinical safety checks... enforced in code, never left
 * to prompt instructions" — was written for meal-plan food choices, which
 * have a checkable ground truth (a food_id either exists or it doesn't).
 * Free-text prose has no equivalent fact to validate against, so the
 * code-enforced boundary here is different in kind: the LLM is given
 * ONLY numbers this system already computed and trusts (adherence rate,
 * alert counts, weight change) and is instructed not to give medical or
 * dietary advice — it may comment on logging behaviour and progress, not
 * prescribe.
 *
 * What code does enforce:
 * - The first sentence (how many days were logged) is written here, never by
 *   the model, so no summary can leave it out.
 * - With too few logged days (AdherenceService's `sufficient_data`) the model
 *   is not asked at all: the note says the data is insufficient.
 * - SummaryTextGuard refuses a note with a figure that was not given, praise,
 *   or a direction the figures contradict. One more try, then the template.
 *
 * The job has no request to take a language from, so the note is written in the
 * one its nutritionist last used the dashboard in (`users.locale`, kept by
 * JwtAuthenticate), Arabic when that is not known. It is stored as written: one
 * who changes language reads the older weeks in the older language.
 *
 * Nothing here can mechanically verify the model didn't drift into advice.
 * Flagged as a real limitation, not silently treated as equivalent to S3-06's
 * validation.
 */
class WeeklySummaryService
{
    private const MIN_SUMMARY_LENGTH = 20;

    private const MAX_SUMMARY_LENGTH = 700;

    /** A note SummaryTextGuard refuses is asked for once more, with the reason. */
    private const MAX_TRIES = 2;

    /**
     * Seconds to wait before each retry after a 429. The weekly job asks
     * for one summary per active client back to back, which trips the
     * provider's per-minute limit on a roster of a dozen or more (seen
     * live: 7 of 19 fell back to the template). This only ever runs in the
     * background job, so waiting costs nobody anything.
     */
    private const RATE_LIMIT_BACKOFF_SECONDS = [15, 30, 60];

    /** Upper bound on a provider-sent Retry-After, so one odd header can't stall the run. */
    private const MAX_RETRY_AFTER_SECONDS = 120;

    public function __construct(
        private readonly AdherenceService $adherence,
        private readonly OpenAiCompatibleClient $llm,
        private readonly SummaryTextGuard $guard,
    ) {}

    /**
     * Generates (or regenerates) the summary for one ISO week and
     * persists it. Idempotent per (subscriber, week_start) — re-running
     * the job for an already-summarised week replaces that row rather
     * than accumulating a second one for the same period.
     */
    /** Whether summaries go through the LLM at all (else every one is the templated fallback). */
    public function usesLlm(): bool
    {
        return $this->llm->isConfigured();
    }

    public function generateForWeek(Subscriber $subscriber, CarbonImmutable $weekStart): AiSummary
    {
        $weekEnd = $weekStart->addDays(6);
        $metrics = $this->collectMetrics($subscriber, $weekStart, $weekEnd);
        $lang = User::query()->whereKey($subscriber->nutritionist_id)->value('locale') === 'en' ? 'en' : 'ar';

        $note = null;
        if ($metrics['sufficient_data'] && $this->llm->isConfigured()) {
            $note = $this->tryGenerateWithLlm($metrics, $subscriber, $lang);
        }

        $isFallback = $note === null;
        $text = $this->coverageSentence($metrics, $lang).' '.($note ?? $this->templatedNote($metrics, $lang));

        // `whereDate`, not `updateOrCreate(['week_start' => ...])`: a
        // plain equality match against a `date`-cast column is not
        // reliable across drivers — the string Eloquent round-trips
        // through the cast is not guaranteed byte-identical between
        // MySQL and SQLite, so the match finds the existing row on one
        // and misses it on the other, appending a duplicate instead of
        // replacing it. Same fix as `MeasurementController`'s
        // `recorded_at` lookup (S4-02) for the identical reason.
        $existing = $subscriber->aiSummaries()
            ->whereDate('week_start', $weekStart->toDateString())
            ->first();

        $attributes = ['summary_text' => $text, 'is_fallback' => $isFallback, 'generated_at' => now()];

        if ($existing !== null) {
            $existing->update($attributes);

            return $existing;
        }

        return $subscriber->aiSummaries()->create($attributes + ['week_start' => $weekStart->toDateString()]);
    }

    /** @return array<string, mixed> */
    private function collectMetrics(Subscriber $subscriber, CarbonImmutable $weekStart, CarbonImmutable $weekEnd): array
    {
        $adherence = $this->adherence->summary($subscriber, $weekStart->toDateString(), $weekEnd->toDateString());

        $alertCounts = $subscriber->alerts()
            // alerts() carries a default orderByDesc('created_at'); MySQL's
            // only_full_group_by rejects that non-aggregated column alongside
            // a bare GROUP BY type with no matching ORDER BY — invisible on
            // SQLite, which is lenient. Same class of bug as AdherenceService's
            // mealLogs()/bodyCompositionReadings() reorder() calls.
            ->reorder()
            ->whereBetween('created_at', [ClinicDay::startUtc($weekStart->toDateString()), ClinicDay::endUtc($weekEnd->toDateString())])
            ->selectRaw('type, count(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $readings = $subscriber->bodyCompositionReadings()
            ->whereBetween('recorded_at', [$weekStart->toDateString(), $weekEnd->toDateString()])
            ->reorder('recorded_at')->orderBy('id')
            ->get(['id', 'weight_kg']);

        return [
            'logged_days' => $adherence['logged_days'],
            'days_in_week' => $adherence['window_days'],
            'days_without_log' => max(0, $adherence['window_days'] - $adherence['logged_days']),
            'required_days' => $adherence['required_days'],
            'sufficient_data' => $adherence['sufficient_data'],
            // A log is one food, not a whole meal.
            'logged_items' => $adherence['total_logs'],
            'on_plan_items' => $adherence['on_plan_logs'],
            'off_plan_items' => $adherence['off_plan_logs'],
            'on_plan_percent' => $adherence['adherence_percent'],
            'previous_on_plan_percent' => $adherence['previous']['adherence_percent'],
            'change_pp' => $adherence['change_pp'],
            'status' => $adherence['status'],
            'alert_counts' => $alertCounts->all(),
            // Signed: negative is a loss, positive a gain — the fallback
            // template and the LLM prompt both read this the same way.
            'weight_change_kg' => $readings->count() >= 2
                ? round((float) $readings->last()->weight_kg - (float) $readings->first()->weight_kg, 1)
                : null,
        ];
    }

    /**
     * The model's note, or null when it could not be had or was refused twice.
     *
     * @param  array<string, mixed>  $metrics
     */
    private function tryGenerateWithLlm(array $metrics, Subscriber $subscriber, string $lang): ?string
    {
        // `required_days` and `sufficient_data` decide whether the model is asked; they are not part of the note.
        $facts = array_diff_key($metrics, ['required_days' => 0, 'sufficient_data' => 0]);
        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($lang)],
            ['role' => 'user', 'content' => (string) json_encode($facts, JSON_UNESCAPED_UNICODE)],
        ];

        foreach (range(1, self::MAX_TRIES) as $try) {
            $response = $this->ask($messages, $subscriber);
            if ($response === null) {
                return null;
            }

            $summary = is_string($response['summary'] ?? null) ? trim($response['summary']) : '';
            $length = mb_strlen($summary);
            $problem = $length < self::MIN_SUMMARY_LENGTH || $length > self::MAX_SUMMARY_LENGTH
                ? 'its length is wrong or the "summary" key is missing'
                : $this->guard->problem($summary, $metrics, $lang);

            if ($problem === null) {
                return $summary;
            }

            // The shape and the reason only, never the text: it is about a patient's week.
            Log::warning('Weekly summary: LLM response failed validation.', ['try' => $try, 'keys' => array_keys($response), 'summary_length' => $length]);
            $messages[2] = ['role' => 'user', 'content' => "Your previous answer was refused because {$problem}. Write it again, following every rule."];
        }

        return null;
    }

    /**
     * One call to the provider, waiting out its rate limits.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @return array<string, mixed>|null
     */
    private function ask(array $messages, Subscriber $subscriber): ?array
    {
        $attempt = 0;
        while (true) {
            try {
                return $this->llm->chatJson($messages, ['temperature' => 0], ['feature' => 'weekly_summary', 'nutritionist_id' => $subscriber->nutritionist_id, 'subscriber_id' => $subscriber->id, 'wait_for_budget' => 70]);
            } catch (AiGenerationException $e) {
                if ($e->getCode() === 429 && $attempt < count(self::RATE_LIMIT_BACKOFF_SECONDS)) {
                    // The provider's own Retry-After when it sends one (capped), else the fixed backoff.
                    $wait = $e->retryAfter !== null
                        ? min($e->retryAfter, self::MAX_RETRY_AFTER_SECONDS)
                        : self::RATE_LIMIT_BACKOFF_SECONDS[$attempt];
                    $attempt++;
                    Sleep::for($wait)->seconds();

                    continue;
                }

                Log::warning('Weekly summary: LLM call failed, falling back to templated summary.', ['error' => $e->getMessage()]);

                return null;
            }
        }
    }

    /**
     * The language is named outright: left to itself, the model once wrote
     * English notes for the Arabic dashboard.
     */
    private function systemPrompt(string $lang): string
    {
        [$write, $praise, $logged] = $lang === 'en'
            ? ['WRITE IN ENGLISH: British English, professional and plain (e.g. 88%, 0.8 kg).', 'excellent, great, perfect, full, encouraging', 'of the logged foods']
            : ["WRITE IN ARABIC: Modern Standard Arabic, professional and plain. Use\nWestern digits (e.g. 88%, 0.8 كجم).", 'ممتاز، رائع، مثالي، كامل، مشجع', 'من الأصناف المسجّلة'];

        return <<<PROMPT
        You write a SHORT weekly note for a nutritionist about one of their
        patients. The nutritionist makes clinical decisions from it, so it
        must be exact and neutral. Never address the patient.

        {$write}

        The user message holds this week's figures:
        - logged_days of days_in_week: days with at least one logged food.
          days_without_log: days with none. What was eaten on those days is
          unknown.
        - logged_items, on_plan_items, off_plan_items: logged foods, and how
          many of them were on or off the plan. These are foods, not meals.
        - on_plan_percent: share of the LOGGED foods that were on the plan.
          It is not adherence over the whole week.
        - previous_on_plan_percent and change_pp: last week's share and the
          difference in points; null means there is nothing to compare with.
        - status: stable, declining or stopped_logging.
        - alert_counts: alerts raised this week, by type.
        - weight_change_kg: negative is a loss, positive a gain; null means
          it was not measured twice this week.

        RULES
        1. Use only these figures, exactly as given. Never calculate, round,
           estimate or add a figure, and never write a number as a word.
        2. No praise, encouragement, flattery or exaggeration. Do not write
           words such as {$praise}.
        3. Say "{$logged}" whenever you give the percentage. If
           days_without_log is above 0, say the percentage does not cover the
           days without a log.
        4. Do not guess causes, intentions or feelings. No medical or dietary
           advice, no foods, no calorie targets, no diagnosis.
        5. Say something improved, fell or stayed the same only if change_pp
           or weight_change_kg shows it. If one is null, do not describe a
           trend for it.
        6. Lead with what most needs the nutritionist's attention: a decline,
           days without a log, off-plan foods, alerts. If nothing does, just
           state the figures.
        7. A sentence with logged_days of days_in_week is already printed
           before your text; do not repeat it.

        Write 2-3 sentences in one paragraph.

        Respond with a single JSON object, no prose, no markdown, matching
        exactly: {"summary": "..."}
        PROMPT;
    }

    /**
     * Opens every summary, whoever writes the rest: a rate means nothing
     * without the number of days behind it.
     *
     * @param  array<string, mixed>  $metrics
     */
    private function coverageSentence(array $metrics, string $lang): string
    {
        $days = $metrics['days_in_week'];

        return $metrics['logged_items'] === 0
            ? trans('weekly_summary.none_logged', [], $lang)
            : trans('weekly_summary.logged', ['logged' => $metrics['logged_days'], 'days' => $lang === 'en' ? "{$days} days" : ArabicCount::days($days)], $lang);
    }

    /**
     * S5-05: deterministic, built directly from the same metrics the LLM
     * would have received — never fails, never calls out.
     *
     * @param  array<string, mixed>  $metrics
     */
    private function templatedNote(array $metrics, string $lang): string
    {
        $say = fn (string $sentence, array $values = [], float $count = 1): string => trans_choice("weekly_summary.{$sentence}", $count, $values, $lang);
        $sentences = [];

        if (! $metrics['sufficient_data']) {
            $sentences[] = $say('too_little');
        } else {
            $sentences[] = $say('share', ['percent' => $metrics['on_plan_percent'], 'on' => $metrics['on_plan_items'], 'total' => $metrics['logged_items']]);
            if ($metrics['days_without_log'] > 0) {
                $sentences[] = $say('share_of_logged_days');
            }

            $points = abs((float) $metrics['change_pp']);
            $sentences[] = match (true) {
                $metrics['change_pp'] === null => $say('nothing_before'),
                $points === 0.0 => $say('same'),
                default => $say($metrics['change_pp'] < 0 ? 'lower' : 'higher', ['points' => $points, 'previous' => $metrics['previous_on_plan_percent']], $points),
            };
        }

        if ($metrics['status'] === AdherenceService::STATUS_STOPPED && $metrics['logged_items'] > 0) {
            $sentences[] = $say('stopped');
        }

        if ($metrics['weight_change_kg'] !== null) {
            $change = (float) $metrics['weight_change_kg'];
            $sentences[] = $change === 0.0 ? $say('weight_same') : $say($change < 0 ? 'weight_down' : 'weight_up', ['kg' => sprintf('%.1f', abs($change))]);
        }

        return implode(' ', $sentences);
    }
}
