<?php

namespace App\Support;

/**
 * The structured medical conditions a nutritionist records, their labels
 * (one place, like AllergyGroups) and the mapping from the old free text to
 * a code.
 */
class ConditionCodes
{
    public const LABELS_AR = [
        'diabetes_type1' => 'سكري النوع الأول',
        'diabetes_type2' => 'سكري النوع الثاني',
        'gestational_diabetes' => 'سكري الحمل',
        'insulin_resistance' => 'مقاومة الإنسولين',
        'prediabetes' => 'ما قبل السكري',
        'hypertension' => 'ارتفاع ضغط الدم',
        'kidney_disease' => 'أمراض الكلى',
        'liver_disease' => 'أمراض الكبد',
        'cancer' => 'السرطان',
        'celiac' => 'الداء البطني (السيلياك)',
        'fluid_retention' => 'احتباس السوائل',
        'other' => 'أخرى',
    ];

    public const LABELS_EN = [
        'diabetes_type1' => 'Type 1 diabetes',
        'diabetes_type2' => 'Type 2 diabetes',
        'gestational_diabetes' => 'Gestational diabetes',
        'insulin_resistance' => 'Insulin resistance',
        'prediabetes' => 'Prediabetes',
        'hypertension' => 'Hypertension',
        'kidney_disease' => 'Kidney disease',
        'liver_disease' => 'Liver disease',
        'cancer' => 'Cancer',
        'celiac' => 'Coeliac disease',
        'fluid_retention' => 'Fluid retention',
        'other' => 'Other',
    ];

    public const CODES = [
        'diabetes_type1', 'diabetes_type2', 'gestational_diabetes', 'insulin_resistance',
        'prediabetes', 'hypertension', 'kidney_disease', 'liver_disease', 'cancer', 'celiac', 'fluid_retention', 'other',
    ];

    /** Every code that means "has diabetes" for the glycemic warnings. */
    public const DIABETES = ['diabetes_type1', 'diabetes_type2', 'gestational_diabetes'];

    /** Conditions whose plans are watched for glycemic index / load: diabetes, insulin resistance and prediabetes. */
    public const GLYCEMIC_WATCH = ['diabetes_type1', 'diabetes_type2', 'gestational_diabetes', 'insulin_resistance', 'prediabetes'];

    /**
     * Keywords (Arabic-normalized substrings) per code, most specific first.
     * Anything unmatched maps to "other" with the original text kept.
     */
    private const KEYWORDS = [
        'gestational_diabetes' => ['سكري الحمل', 'سكر الحمل', 'gestational'],
        'diabetes_type1' => ['النوع الاول', 'نوع اول', 'نوع 1', 'type 1', 'type1', 'سكري الاطفال'],
        'diabetes_type2' => ['النوع الثاني', 'نوع ثاني', 'نوع 2', 'type 2', 'type2'],
        'prediabetes' => ['ما قبل السكري', 'قبل السكري', 'prediabet'],
        'insulin_resistance' => ['مقاومة الانسولين', 'مقاومه الانسولين', 'insulin resistance'],
        'hypertension' => ['ضغط', 'hypertension', 'blood pressure'],
        'kidney_disease' => ['كلى', 'كلية', 'كلوي', 'kidney', 'renal'],
        'liver_disease' => ['كبد', 'liver', 'hepat'],
        // Phase 1, D1. Before `cancer`: "تورم" (swelling) contains "ورم".
        'fluid_retention' => ['احتباس', 'وذمة', 'تورم', 'edema', 'oedema', 'fluid retention'],
        'celiac' => ['سيلياك', 'بطني', 'حساسية القمح', 'celiac', 'coeliac'],
        'cancer' => ['سرطان', 'ورم', 'cancer', 'tumor', 'tumour'],
        // A bare "سكري" (no type said) is left to the nutritionist: type 2
        // is the common case but it is not this code's call to make.
    ];

    /** @return array<string, string> */
    public static function labels(string $lang = 'ar'): array
    {
        return $lang === 'en' ? self::LABELS_EN : self::LABELS_AR;
    }

    /** Arabic unless told otherwise: the list mirrored into the health profile is always Arabic. */
    public static function label(string $code, ?string $otherText = null, string $lang = 'ar'): string
    {
        return $code === 'other' ? (string) $otherText : self::labels($lang)[$code];
    }

    /** @return array{code: string, other_text: ?string} */
    public static function fromText(string $text): array
    {
        $haystack = ArabicText::normalize(mb_strtolower(trim($text)));

        foreach (self::KEYWORDS as $code => $words) {
            foreach ($words as $word) {
                if (str_contains($haystack, ArabicText::normalize(mb_strtolower($word)))) {
                    return ['code' => $code, 'other_text' => null];
                }
            }
        }

        return ['code' => 'other', 'other_text' => mb_substr(trim($text), 0, 100)];
    }
}
