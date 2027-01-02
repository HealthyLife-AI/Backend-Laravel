<?php

namespace App\Services\AiSummaries;

/**
 * Checks the model's weekly note against the figures it was given, in code:
 * a prompt can ask for accuracy, it cannot guarantee it. A note is refused when it
 *
 * - states a number that is not one of the figures (percentages are compared
 *   with the percentages only, so "100%" cannot hide behind a count);
 * - praises or exaggerates ("ممتاز", "بشكل كامل");
 * - claims the opposite of the recorded direction, of the weight or the rate;
 * - is not in the nutritionist's language.
 */
class SummaryTextGuard
{
    /**
     * What each check looks for. The Arabic is compared without diacritics (see normalise()) and its praise is matched
     * inside words, where its endings are; the English, as whole words.
     */
    private const PATTERNS = [
        'ar' => [
            'percent' => '%|(?:بال|في ال)م(?:ا)?ئه',
            'praise' => 'ممتاز|رائع|مثالي|استثنائ|مذهل|مبهر|متميز|مشجع|تهاني|احسنت|كامل|جيد جد',
            'weight_down' => '(?:انخف\S*|نزل|نقص|تراجع|فقد\S*)\s+(?:في\s+)?(?:ال)?وزن',
            'weight_up' => '(?:ارتف\S*|زاد|زياده|ازداد|ازدياد)\s+(?:في\s+)?(?:ال)?وزن',
            'improved' => 'تحسن|تقدم ملحوظ',
        ],
        'en' => [
            'percent' => '%|per\s?cent(?!age)',
            'praise' => '\b(?:excellent|great|perfect|outstanding|amazing|impressive|remarkable|fantastic|wonderful|brilliant|superb|exceptional|encouraging|complete|full)(?:l?y)?\b|\bcongratulat|\bwell done\b|\b(?:very good|good job)\b',
            'weight_down' => '\bweight\s+(?:(?:has|had|was|is|went|gone|also|then|slightly|about|by|\d+(?:\.\d+)?|kg)\s+)*(?:fell|fallen|dropped|decreased|declined|reduced|down|lower)\b|\b(?:loss|drop|decrease|decline|fall|reduction)\s+(?:in|of)\s+(?:body\s+)?weight\b|\bweight\s+loss\b|\blost\s+(?:weight\b|\d)',
            'weight_up' => '\bweight\s+(?:(?:has|had|was|is|went|gone|also|then|slightly|about|by|\d+(?:\.\d+)?|kg)\s+)*(?:rose|risen|increased|climbed|up|higher)\b|\b(?:gain|rise|increase)\s+(?:in|of)\s+(?:body\s+)?weight\b|\bweight\s+gain\b|\bgained\s+(?:weight\b|\d)',
            'improved' => '\bimprov\w*|\bbetter\b|\b(?:notable|clear|good|real)\s+progress\b',
        ],
    ];

    /**
     * @param  array<string, mixed>  $metrics
     * @param  string  $lang  the language it had to be written in, 'ar' or 'en'
     * @return string|null why the text is refused, in English for the model's second try and the log; null when it is fine
     */
    public function problem(string $text, array $metrics, string $lang = 'ar'): ?string
    {
        $plain = $this->normalise($text);
        $finds = fn (string $what): bool => preg_match('/'.self::PATTERNS[$lang][$what].'/iu', $plain) === 1;

        if ((preg_match('/\p{Arabic}/u', $plain) === 1) !== ($lang === 'ar')) {
            return 'it is not written in '.($lang === 'ar' ? 'Arabic' : 'English');
        }

        preg_match_all('/(\d+(?:\.\d+)?)\s*('.self::PATTERNS[$lang]['percent'].')?/iu', $plain, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $isPercent = ($match[2] ?? '') !== '';
            if (! $this->isKnown((float) $match[1], $isPercent ? $this->percents($metrics) : $this->counts($metrics))) {
                return "it states {$match[1]}".($isPercent ? '%' : '').', which is not one of the given figures';
            }
        }

        if (preg_match('/'.self::PATTERNS[$lang]['praise'].'/iu', $plain, $praise) === 1) {
            return "it praises or exaggerates (\"{$praise[0]}\")";
        }

        $weight = $metrics['weight_change_kg'];
        if ($weight !== null && $weight >= 0 && $finds('weight_down')) {
            return 'it says the weight went down, but it did not';
        }
        if ($weight !== null && $weight <= 0 && $finds('weight_up')) {
            return 'it says the weight went up, but it did not';
        }

        $change = $metrics['change_pp'];
        if (($change === null || $change <= 0) && $finds('improved')) {
            return 'it claims an improvement the figures do not show';
        }

        return null;
    }

    /** Latin digits, no diacritics or tatweel, plain alef and heh: so one spelling is compared. */
    private function normalise(string $text): string
    {
        $text = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.', '٪' => '%', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه',
        ]);

        return (string) preg_replace('/[\x{0640}\x{064B}-\x{0652}]/u', '', $text);
    }

    /** @param  list<float>  $known */
    private function isKnown(float $number, array $known): bool
    {
        foreach ($known as $value) {
            if (abs($number - $value) < 0.05 || $number === round($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return list<float>
     */
    private function percents(array $metrics): array
    {
        return array_values(array_map(floatval(...), array_filter(
            [$metrics['on_plan_percent'], $metrics['previous_on_plan_percent']],
            fn ($value) => $value !== null,
        )));
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return list<float>
     */
    private function counts(array $metrics): array
    {
        $values = [
            $metrics['logged_days'], $metrics['days_in_week'], $metrics['days_without_log'],
            $metrics['logged_items'], $metrics['on_plan_items'], $metrics['off_plan_items'],
            $metrics['change_pp'], $metrics['weight_change_kg'], ...array_values($metrics['alert_counts']),
        ];

        return array_values(array_map(fn ($value) => abs((float) $value), array_filter($values, fn ($value) => $value !== null)));
    }
}
