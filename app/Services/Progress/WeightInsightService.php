<?php

namespace App\Services\Progress;

use App\Exceptions\Ai\AiGenerationException;
use App\Models\PatientCheckin;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\WeightInsight;
use App\Services\Adherence\AdherenceService;
use App\Services\Ai\OpenAiCompatibleClient;
use App\Services\Wellbeing\WellbeingService;
use App\Support\ArabicCount;
use App\Support\ArabicText;
use App\Support\ClinicDay;
use App\Support\Digits;
use App\Support\RegionalCountry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Phase 3, C: why did the weight move between the two latest readings?
 *
 * The server computes the FACTS (the change, how well the patient followed
 * the plan, off-plan and high-sodium logs, what the last check-ins said) and
 * a few booleans from them (a water fluctuation is likely; the change fits
 * the plan). The model is asked only to word them in two or three kind
 * sentences, and its reply is thrown away for the deterministic fallback
 * text when it invents a number, runs long, or says anything from the
 * blocklist (medicines, diagnoses, calories).
 *
 * What is sent to the model: the facts. Never the name, phone, conditions,
 * medications or any free-text note. The facts contain no free text at all.
 *
 * Cached per reading pair (`weight_insights`, unique per subscriber and end
 * date): a new reading is a new pair, a corrected reading changes the change
 * and so regenerates. The nutritionist can also ask for a fresh wording.
 *
 * In Arabic, and for a reader of the English website in English: each language
 * is worded the first time someone reads in it, from the same facts.
 */
class WeightInsightService
{
    public function __construct(
        private readonly OpenAiCompatibleClient $llm,
        private readonly AdherenceService $adherence,
    ) {}

    /**
     * The window and its facts, or null with fewer than two readings, or when the
     * latest two (or the first one at least `min_days` earlier) are too far
     * apart to be explained by the days between them.
     *
     * @return array{from_date: string, to_date: string, facts: array<string, mixed>}|null
     */
    public function facts(Subscriber $subscriber): ?array
    {
        $window = $this->window($subscriber);

        if ($window === null) {
            return null;
        }

        [$from, $to] = $window;
        $days = (int) $from['at']->diffInDays($to['at']);
        $change = round($to['kg'] - $from['kg'], 1);

        // One window for every count below: the `days` calendar days AFTER the first weigh-in, up to and
        // including the last (the change happened in them). So `logged_days` can never exceed `days`.
        $start = $from['at']->addDay()->toDateString();
        $end = $to['at']->toDateString();

        $adherence = $this->adherence->summary($subscriber, $start, $end);

        $zone = ClinicDay::zoneFor($subscriber);
        $logs = $subscriber->mealLogs()->reorder()
            ->loggedBetween($start, $end, $zone)
            ->with('food:id,sodium_mg_per_100g')->get(['id', 'food_id', 'logged_at']);

        $sodiumLimit = (float) config('nutrition.high_sodium_mg_per_100g');
        $highSodium = $logs->filter(fn ($log) => $log->food?->sodium_mg_per_100g !== null && (float) $log->food->sodium_mg_per_100g >= $sodiumLimit)->count();
        $loggedDays = $logs->map(fn ($log) => ClinicDay::ymdOf($log->logged_at, $zone))->unique()->count();

        $adherencePercent = $adherence['adherence_percent'] === null ? null : round((float) $adherence['adherence_percent'], 1);

        $water = (abs($change) < (float) config('weight_insight.water_change_kg') && $days <= (int) config('weight_insight.water_max_days'))
            || $highSodium >= (int) config('weight_insight.water_high_sodium_logs');

        return [
            'from_date' => $from['at']->toDateString(),
            'to_date' => $to['at']->toDateString(),
            'facts' => [
                'change_kg' => $change,
                'days' => $days,
                'adherence_percent' => $adherencePercent,
                'logged_days' => $loggedDays,
                'off_plan_meals' => (int) $adherence['off_plan_logs'],
                'high_sodium_logs' => $highSodium,
                'checkins' => $this->checkinSignals($subscriber, $start, $end),
                'likely_water_fluctuation' => $water,
                'consistent_with_plan' => $this->directionMatchesGoal($subscriber, $change)
                    && $adherencePercent !== null && $adherencePercent >= (float) config('weight_insight.consistent_adherence_percent'),
                // Phase 4, C4: three or more short nights in the window. A yes / no only: the model never sees hours or nights.
                'short_sleep' => app(WellbeingService::class)->shortNights($subscriber, $start, $end) >= (int) config('weight_insight.short_sleep_nights'),
                // The only personal detail the model gets: the grammatical gender to address the patient in.
                'gender' => $this->gender($subscriber),
                // How the note is worded: Palestinian for a Palestinian nutritionist's patient, Modern Standard Arabic otherwise.
                'dialect' => $this->dialect($subscriber),
            ],
        ];
    }

    /**
     * The cached insight for the latest reading pair; written (once per language)
     * when there is none yet, or when the pair or its change differs from what was
     * cached.
     */
    public function ensure(Subscriber $subscriber, string $lang = 'ar'): ?WeightInsight
    {
        $computed = $this->facts($subscriber);

        if ($computed === null) {
            return null;
        }

        $cached = $this->cached($subscriber, $computed['to_date']);

        $current = $cached !== null
            && (int) $cached->text_version === (int) config('weight_insight.text_version')
            && ($cached->facts['gender'] ?? null) === $computed['facts']['gender']
            && $cached->from_date->toDateString() === $computed['from_date']
            && (float) ($cached->facts['change_kg'] ?? NAN) === (float) $computed['facts']['change_kg'];

        if (! $current) {
            return $this->store($subscriber, $computed, $lang);
        }

        // The second language words the facts the first one did, so the two say the same thing.
        return $cached->isWrittenIn($lang) ? $cached : $this->store($subscriber, ['facts' => $cached->facts] + $computed, $lang, keepOther: true);
    }

    /** A fresh wording for the same pair (the nutritionist asked for it); the other language gets its own when it is next read. */
    public function regenerate(Subscriber $subscriber, string $lang = 'ar'): ?WeightInsight
    {
        $computed = $this->facts($subscriber);

        return $computed === null ? null : $this->store($subscriber, $computed, $lang);
    }

    /**
     * What the patient gets: null while hidden or without a pair, and never
     * more than the change itself next to the text.
     *
     * @return array{from_date: string, to_date: string, change_kg: float, text: string, text_ar: string}|null
     */
    public function forPatient(Subscriber $subscriber, string $lang = 'ar'): ?array
    {
        if (! $subscriber->show_weight_insight) {
            return null;
        }

        $insight = $this->ensure($subscriber, $lang);

        return $insight === null ? null : [
            'from_date' => $insight->from_date->toDateString(),
            'to_date' => $insight->to_date->toDateString(),
            'change_kg' => (float) $insight->facts['change_kg'],
            'text' => $insight->text($lang),
            'text_ar' => $insight->text_ar,
        ];
    }

    /**
     * The nutritionist's view: the text, whether it is the automatic fallback,
     * and every fact it was built from.
     *
     * @return array<string, mixed>
     */
    public function present(WeightInsight $insight, string $lang = 'ar'): array
    {
        return [
            'from_date' => $insight->from_date->toDateString(),
            'to_date' => $insight->to_date->toDateString(),
            'change_kg' => (float) $insight->facts['change_kg'],
            'text' => $insight->text($lang),
            'text_ar' => $insight->text_ar,
            'is_fallback' => $insight->reason($lang) !== null,
            // Nutritionist only: why the fixed text was used (null when the model's was).
            'fallback_reason' => $insight->reason($lang),
            'generated_at' => $insight->generated_at->toIso8601String(),
            'facts' => $insight->facts,
        ];
    }

    /** @param  array{from_date: string, to_date: string, facts: array<string, mixed>}  $computed */
    private function store(Subscriber $subscriber, array $computed, string $lang, bool $keepOther = false): WeightInsight
    {
        [$text, $reason] = $this->words($computed['facts'], $subscriber, $lang);

        $insight = $this->cached($subscriber, $computed['to_date'])
            ?? new WeightInsight(['subscriber_id' => $subscriber->id, 'to_date' => $computed['to_date']]);

        if (! $keepOther) {
            $insight->fill([
                'text_ar' => $this->fallbackText($computed['facts']), 'is_fallback' => true, 'fallback_reason' => WeightInsight::NOT_REQUESTED,
                'text_en' => null, 'fallback_reason_en' => null,
            ]);
        }

        $insight->fill([
            'from_date' => $computed['from_date'], 'facts' => $computed['facts'], 'text_version' => (int) config('weight_insight.text_version'), 'generated_at' => now(),
        ] + ($lang === 'en'
            ? ['text_en' => $text, 'fallback_reason_en' => $reason]
            : ['text_ar' => $text, 'is_fallback' => $reason !== null, 'fallback_reason' => $reason]
        ))->save();

        return $insight;
    }

    private function cached(Subscriber $subscriber, string $toDate): ?WeightInsight
    {
        // whereDate: a date column may carry a time part on some drivers (SQLite), and the unique key must still find its row.
        return WeightInsight::query()->where('subscriber_id', $subscriber->id)->whereDate('to_date', $toDate)->first();
    }

    /**
     * The text to show and, when it is the fixed fallback, why (null = the model's own words).
     *
     * @param  array<string, mixed>  $facts
     * @return array{0: string, 1: string|null} text, fallback_reason
     */
    public function words(array $facts, ?Subscriber $subscriber = null, string $lang = 'ar'): array
    {
        if (! $this->llm->isConfigured()) {
            return $this->fallback($facts, 'not_configured', $lang);
        }

        try {
            $reply = $this->llm->chatJson([
                ['role' => 'system', 'content' => $lang === 'en' ? $this->englishPrompt() : $this->systemPrompt((string) ($facts['dialect'] ?? 'ps'))],
                // English has no grammatical gender and no dialect to choose, so neither is sent.
                ['role' => 'user', 'content' => json_encode($lang === 'en' ? Arr::except($facts, ['gender', 'dialect']) : $facts, JSON_UNESCAPED_UNICODE)],
            ], ['max_completion_tokens' => 600], ['feature' => 'weight_insight', 'nutritionist_id' => $subscriber?->nutritionist_id, 'subscriber_id' => $subscriber?->id]);
        } catch (AiGenerationException $e) {
            // The message, never the facts.
            Log::warning('Weight insight: provider failed.', ['reason' => $e->getMessage()]);

            return $this->fallback($facts, 'provider_failed', $lang);
        }

        [$text, $reason] = $this->evaluate((string) ($reply['text'] ?? ''), $facts, $lang);

        return $text === null ? $this->fallback($facts, $reason, $lang) : [$text, null];
    }

    /**
     * The reply as it will be shown, or null when it must be thrown away.
     *
     * @param  array<string, mixed>  $facts
     */
    public function accepted(string $text, array $facts, string $lang = 'ar'): ?string
    {
        return $this->evaluate($text, $facts, $lang)[0];
    }

    /**
     * Judges a reply: empty, in Arabic for a reader in English, too long, a number
     * that is not in the facts, or a blocklisted whole word. Returns the text to
     * show, or null and the reason.
     *
     * @param  array<string, mixed>  $facts
     * @return array{0: string|null, 1: string|null} text, reason
     */
    public function evaluate(string $text, array $facts, string $lang = 'ar'): array
    {
        $text = trim($text);

        if ($text === '') {
            return [null, 'empty'];
        }

        if ($lang === 'en' && preg_match('/\p{Arabic}/u', $text) === 1) {
            return [null, 'rejected_language'];
        }

        $msa = ($facts['dialect'] ?? 'ps') === 'msa';
        $closing = (string) config(match (true) {
            $lang === 'en' => 'weight_insight.closing_en',
            $msa => 'weight_insight.closing_msa',
            default => 'weight_insight.closing_ar',
        });
        if (! str_ends_with($text, $closing)) {
            $text = rtrim($text).' '.$closing;
        }

        if (mb_strlen($text) > (int) config('weight_insight.max_chars')) {
            return [null, 'rejected_length'];
        }

        if ($this->inventsNumbers($text, $facts)) {
            return [null, 'rejected_digit'];
        }

        $dialect = $lang === 'en' ? null : $this->dialectWord($text, $msa);
        if ($dialect !== null) {
            return [null, "rejected_dialect:{$dialect}"];
        }

        $word = $lang === 'en' ? $this->blockedEnglishWord($text) : $this->blockedWord($text);
        if ($word !== null) {
            return [null, "rejected_blocklist:{$word}"];
        }

        return [$text, null];
    }

    /**
     * The first blocklisted word the text contains AS A WORD, counting the
     * prefixes and suffixes Arabic writes onto it:
     *
     * - prefixes, in this order: و / ف, then ب / ل / ك, then ال (or the
     *   contracted لل): "السكر", "للسكري", "بالسكري", "والضغط", "فالدواء", "كالدواء";
     * - pronoun suffixes: ك كم كن ه ها هم هن ي نا (كِ loses its vowel mark first):
     *   "دوائك", "مرضها", "علاجي", "ضغطك".
     *
     * A longer word that merely contains one ("مسكرات", "اضغط") is not a match.
     * Over-blocking ("ضغط الشغل") is accepted on purpose: the patient then gets
     * the fixed text. Spelling variants of alef, taa marbuta, the diacritics and
     * the hamza carriers are ignored, so "دواء" is found inside "دوائك".
     */
    private function blockedWord(string $text): ?string
    {
        $haystack = $this->bare($text);

        foreach ((array) config('weight_insight.blocklist') as $word) {
            $needle = preg_quote($this->bare($word), '/');

            $pattern = '/(?<![\p{L}\p{N}])(?:[وف])?(?:لل|[بلك]?(?:ال)?)'.$needle.'(?:كم|كن|ها|هم|هن|نا|ك|ه|ي)?(?![\p{L}\p{N}])/u';

            if (preg_match($pattern, $haystack) === 1) {
                return $word;
            }
        }

        return null;
    }

    /** The same for a text in English: a whole word or its plural, in any case ("sugar", not "sugary"). */
    private function blockedEnglishWord(string $text): ?string
    {
        foreach ((array) config('weight_insight.blocklist_en') as $word) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?:s|es)?(?![\p{L}\p{N}])/iu', $text) === 1) {
                return $word;
            }
        }

        return null;
    }

    /**
     * An Egyptian form ("ده", "كده", "إزاي") used as a word, with at most a و / ف in front ("وده").
     * Exact on purpose: no other prefix or suffix, so "بدي" (Levantine "I want") is not "دي".
     */
    private function dialectWord(string $text, bool $msa = false): ?string
    {
        $haystack = $this->bare($text);

        foreach ([...(array) config('weight_insight.dialect_blocklist'), ...($msa ? (array) config('weight_insight.dialect_blocklist_msa') : [])] as $word) {
            $needle = preg_quote($this->bare($word), '/');

            if (preg_match('/(?<![\p{L}\p{N}])[وف]?'.$needle.'(?![\p{L}\p{N}])/u', $haystack) === 1) {
                return $word;
            }
        }

        return null;
    }

    /** ps | msa: Palestinian dialect only for the patient of a Palestinian nutritionist. */
    private function dialect(Subscriber $subscriber): string
    {
        $country = User::query()->whereKey($subscriber->nutritionist_id)->value('country') ?: RegionalCountry::default();

        return $country === 'PS' ? 'ps' : 'msa';
    }

    /** male | female | unknown: the grammatical gender the patient is addressed in. */
    private function gender(Subscriber $subscriber): string
    {
        $gender = $subscriber->healthProfile?->gender;

        return in_array($gender, ['male', 'female'], true) ? $gender : 'unknown';
    }

    /** Normalized spelling with the hamza carriers dropped (دواء / دوائك share a stem). */
    private function bare(string $text): string
    {
        return strtr((string) ArabicText::normalize($text), ['ء' => '', 'ئ' => '', 'ؤ' => '']);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{0: string, 1: string} text, reason
     */
    private function fallback(array $facts, ?string $reason, string $lang): array
    {
        $reason ??= 'rejected';
        Log::info('Weight insight: fixed text used.', ['reason' => $reason]);

        return [$this->fallbackText($facts, $lang), $reason];
    }

    /** @param  array<string, mixed>  $facts */
    public function fallbackText(array $facts, string $lang = 'ar'): string
    {
        $change = (float) $facts['change_kg'];
        $msa = ($facts['dialect'] ?? 'ps') === 'msa';
        $phrases = (array) config(match (true) {
            $lang === 'en' => 'weight_insight.change_phrase_en',
            $msa => 'weight_insight.change_phrase_msa',
            default => 'weight_insight.change_phrase',
        });

        $phrase = $change == 0.0
            ? $phrases['flat']
            : str_replace(':kg', number_format(abs($change), 1, '.', ''), $change < 0 ? $phrases['down'] : $phrases['up']);

        $key = match (true) {
            (bool) $facts['likely_water_fluctuation'] => 'water_fluctuation',
            (bool) $facts['consistent_with_plan'] => 'consistent',
            default => 'neutral',
        };

        if ($lang === 'en') {
            $days = (int) $facts['days'];

            return strtr((string) config("weight_insight.fallback_en.{$key}"), [':change' => $phrase, ':days' => $days.' '.Str::plural('day', $days)]);
        }

        $gender = in_array($facts['gender'] ?? null, ['male', 'female'], true) ? $facts['gender'] : 'unknown';

        return strtr((string) config(($msa ? 'weight_insight.fallback_msa' : 'weight_insight.fallback').".{$key}.{$gender}"), [':change' => $phrase, ':days' => ArabicCount::days((int) $facts['days'])]);
    }

    /**
     * The only figures a reply may carry: the size of the change (one decimal,
     * "1.2") and the number of days. Adherence, off-plan meals, sodium logs and
     * the check-in signals are described in words, never with a number. Any other
     * number, in Latin or Arabic-Indic digits, means the model wrote a figure the
     * rules do not allow: reject the whole reply rather than repair it.
     *
     * @param  array<string, mixed>  $facts
     */
    private function inventsNumbers(string $text, array $facts): bool
    {
        $allowed = [
            number_format(abs((float) ($facts['change_kg'] ?? 0)), 1, '.', ''),
            (string) (int) ($facts['days'] ?? 0),
        ];

        preg_match_all('/\d+(?:[.,٫]\d+)?/u', Digits::toLatin($text), $found);

        foreach ($found[0] as $number) {
            if (! in_array(str_replace([',', '٫'], '.', $number), $allowed, true)) {
                return true;
            }
        }

        return false;
    }

    private function systemPrompt(string $dialect = 'ps'): string
    {
        $prompt = <<<'PROMPT'
            You write a short note for a patient of a nutritionist, in Arabic, explaining why their weight changed.

            You are given computed facts as JSON. Use ONLY these facts. Do not compute, estimate or add anything.
            Fields: change_kg (negative = lost weight), days (the period), adherence_percent (share of logged meals that were on the plan),
            logged_days, off_plan_meals, high_sodium_logs, checkins (what the patient reported: appetite, sleep, main barriers; may be null),
            likely_water_fluctuation, consistent_with_plan, short_sleep (true when the patient slept little on several nights; you may say sleep has been short, in words only: never hours or a number of nights),
            gender (the patient's grammatical gender: male, female or unknown).

            Reply as JSON: {"text": "..."}

            Language:
            - Palestinian Levantine Arabic, as spoken in Palestine (e.g. هاد، هيك، كتير، بيطلع، بدك). NO Egyptian forms at all:
              never ده، دي، كده، إزاي، عشان كده.
            - Address the patient by gender. male: masculine forms (كمّل، ما تقلق). female: feminine forms (كمّلي، ما تقلقي).
              unknown: gender-neutral phrasing that avoids gendered verbs and adjectives addressed to the patient (use "خلّينا نكمّل").

            The text must be:
            - 2 to 3 short sentences, friendly, addressed to the patient ("وزنك", "أكلك");
            - based only on the facts; when likely_water_fluctuation is true, say that part of the change is normal water and salt fluctuation;
            - at most 350 characters, ending with exactly: وأخصائيتك بتتابع معك.

            Numbers: the ONLY numbers allowed are change_kg, written as "حوالي X كغ" with one decimal and no minus sign, and days.
            Describe everything else in words, never with a number: adherence ("التزامك كان عالي / متوسط / قليل"), off-plan meals
            ("كم وجبة برّا الخطة"), high-sodium logs, logged days, and the check-in answers.
            Write counts with correct Arabic agreement: يوم واحد، يومين، 5 أيام، 12 يومًا.

            Never give medical advice, never name a disease, medicine or diagnosis, never mention calories,
            never blame the patient, never promise a result.
            PROMPT;

        if ($dialect !== 'msa') {
            return $prompt;
        }

        return strtr($prompt, [
            '- Palestinian Levantine Arabic, as spoken in Palestine (e.g. هاد، هيك، كتير، بيطلع، بدك). NO Egyptian forms at all:
              never ده، دي، كده، إزاي، عشان كده.' => '- Modern Standard Arabic (فصحى مبسّطة), neutral and warm, with no dialect at all: never هاد، هيك، كتير، بيطلع، بدك
              and never ده، دي، كده، إزاي، عشان كده.',
            'وأخصائيتك بتتابع معك.' => 'وأخصائيتك تتابع معك.',
            'masculine forms (كمّل، ما تقلق)' => 'masculine forms (واصل، لا تقلق)',
            'feminine forms (كمّلي، ما تقلقي)' => 'feminine forms (واصلي، لا تقلقي)',
            '(use "خلّينا نكمّل")' => '(use "لنواصل")',
            '"حوالي X كغ"' => '"نحو X كغ"',
        ]);
    }

    private function englishPrompt(): string
    {
        return <<<'PROMPT'
            You write a short note in British English for a patient of a nutritionist, explaining why their weight changed.

            You are given computed facts as JSON. Use ONLY these facts. Do not compute, estimate or add anything.
            Fields: change_kg (negative = lost weight), days (the period), adherence_percent (share of logged meals that were on the plan),
            logged_days, off_plan_meals, high_sodium_logs, checkins (what the patient reported: appetite, sleep, main barriers; may be null),
            likely_water_fluctuation, consistent_with_plan, short_sleep (true when the patient slept little on several nights; you may say sleep has been short, in words only: never hours or a number of nights).

            Reply as JSON: {"text": "..."}

            The text must be:
            - plain, warm British English, addressed to the patient ("your weight", "your meals"), in words that fit anyone: you do not know their gender;
            - 2 to 3 short sentences;
            - based only on the facts; when likely_water_fluctuation is true, say that part of the change is normal water and salt fluctuation;
            - at most 350 characters, ending with exactly: Your nutritionist is following this with you.

            Numbers: the ONLY numbers allowed are change_kg, written as "about X kg" with one decimal and no minus sign, and days ("over X days").
            Describe everything else in words, never with a number: adherence ("you kept close to your plan", "you kept fairly close to your plan",
            "it was hard to keep to the plan"), off-plan meals ("some meals outside the plan"), high-sodium logs ("salty foods"), logged days, and the check-in answers.

            Never give medical advice, never name a disease, medicine or diagnosis, never mention calories,
            never blame the patient, never promise a result.
            PROMPT;
    }

    /**
     * The two readings the explanation is about: the latest, and the nearest one
     * at least `min_days` earlier, and no more than `max_days` before it.
     *
     * @return array{0: array{at: CarbonImmutable, kg: float}, 1: array{at: CarbonImmutable, kg: float}}|null from, to
     */
    private function window(Subscriber $subscriber): ?array
    {
        $readings = $subscriber->bodyCompositionReadings()->reorder()->whereNotNull('weight_kg')
            ->orderByDesc('recorded_at')->orderByDesc('id')->get(['id', 'recorded_at', 'weight_kg']);

        // One reading per day: the last one entered.
        $perDay = $readings->unique(fn ($r) => $r->recorded_at->toDateString())->values();

        if ($perDay->count() < 2) {
            return null;
        }

        $latest = $perDay->first();
        $to = ['at' => CarbonImmutable::parse($latest->recorded_at->toDateString()), 'kg' => (float) $latest->weight_kg];

        foreach ($perDay->slice(1) as $reading) {
            $at = CarbonImmutable::parse($reading->recorded_at->toDateString());
            $gap = (int) $at->diffInDays($to['at']);

            if ($gap < (int) config('weight_insight.min_days')) {
                continue;
            }

            return $gap > (int) config('weight_insight.max_days') ? null : [['at' => $at, 'kg' => (float) $reading->weight_kg], $to];
        }

        return null;
    }

    private function directionMatchesGoal(Subscriber $subscriber, float $change): bool
    {
        return match ($subscriber->patientGoal?->goal_type) {
            'weight_loss' => $change < 0,
            'weight_gain', 'muscle_gain' => $change > 0,
            'weight_maintenance' => abs($change) < (float) config('weight_insight.water_change_kg'),
            default => false,
        };
    }

    /**
     * What the patient said in the check-ins answered inside the window: the
     * latest appetite and sleep, and the (up to two) barriers named most often.
     * Fixed answer codes only; the free-text note is never read.
     *
     * @return array{appetite: ?string, sleep: ?string, barriers: list<string>}|null
     */
    private function checkinSignals(Subscriber $subscriber, string $from, string $to): ?array
    {
        $checkins = PatientCheckin::query()->where('subscriber_id', $subscriber->id)
            ->where('status', PatientCheckin::STATUS_SUBMITTED)
            ->whereBetween('submitted_at', [ClinicDay::startUtc($from), ClinicDay::endUtc($to)])
            ->orderByDesc('submitted_at')->orderByDesc('id')->get(['id', 'answers', 'submitted_at']);

        if ($checkins->isEmpty()) {
            return null;
        }

        $counts = [];
        foreach ($checkins as $checkin) {
            foreach ((array) ($checkin->answers['barriers'] ?? []) as $barrier) {
                if ($barrier !== 'none') {
                    $counts[$barrier] = ($counts[$barrier] ?? 0) + 1;
                }
            }
        }
        arsort($counts);

        return [
            'appetite' => $checkins->first(fn ($c) => isset($c->answers['appetite']))?->answers['appetite'],
            'sleep' => $checkins->first(fn ($c) => isset($c->answers['sleep']))?->answers['sleep'],
            'barriers' => array_slice(array_keys($counts), 0, 2),
        ];
    }
}
