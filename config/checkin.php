<?php

/*
|--------------------------------------------------------------------------
| Periodic check-in questionnaire (Phase 2, A)
|--------------------------------------------------------------------------
|
| PENDING CLINICAL REVIEW: the questions, their options and the flag rules
| below are the pilot nutritionist's draft. Question keys and option values
| are stable identifiers the app and stored answers rely on: change a LABEL
| freely, but a key or value only together with a new `version`.
| `label_en` is the same label for a reader in English: change the two together.
|
| Answers are validated against this file on the server, and the version they
| were validated against is stored with them.
|
| types: single (one option), multi (up to `max` options), text (free, `max` characters).
|
*/

return [

    'version' => 1,

    'questions' => [
        [
            'key' => 'adherence',
            'type' => 'single',
            'required' => true,
            'label' => 'كيف كان التزامك بالخطة هالفترة؟',
            'label_en' => 'How well have you followed your plan lately?',
            'options' => [
                ['value' => 'excellent', 'label' => 'ممتاز', 'label_en' => 'Very well'],
                ['value' => 'good', 'label' => 'جيد', 'label_en' => 'Well'],
                ['value' => 'fair', 'label' => 'متوسط', 'label_en' => 'So-so'],
                ['value' => 'poor', 'label' => 'ضعيف', 'label_en' => 'Not very well'],
            ],
        ],
        [
            'key' => 'barriers',
            'type' => 'multi',
            'required' => true,
            'max' => 3,
            'label' => 'شو أكثر شي صعّب عليك؟',
            'label_en' => 'What got in your way the most?',
            'options' => [
                ['value' => 'time', 'label' => 'الوقت', 'label_en' => 'Time'],
                ['value' => 'food_availability', 'label' => 'توفر الأكل', 'label_en' => 'Finding the right food'],
                ['value' => 'budget', 'label' => 'الميزانية', 'label_en' => 'Cost'],
                ['value' => 'occasions', 'label' => 'المناسبات والعزايم', 'label_en' => 'Social occasions'],
                ['value' => 'hunger', 'label' => 'الجوع والشهية', 'label_en' => 'Hunger and appetite'],
                ['value' => 'mood', 'label' => 'المزاج والتوتر', 'label_en' => 'Mood and stress'],
                ['value' => 'work_study', 'label' => 'الدوام أو الدراسة', 'label_en' => 'Work or studies'],
                // Exclusive: chosen on its own.
                ['value' => 'none', 'label' => 'ولا شي', 'label_en' => 'Nothing'],
            ],
        ],
        [
            'key' => 'appetite',
            'type' => 'single',
            'required' => true,
            'label' => 'كيف كانت شهيتك؟',
            'label_en' => 'How has your appetite been?',
            'options' => [
                ['value' => 'lower', 'label' => 'أقل من العادة', 'label_en' => 'Lower than usual'],
                ['value' => 'normal', 'label' => 'طبيعية', 'label_en' => 'Normal'],
                ['value' => 'higher', 'label' => 'أكثر من العادة', 'label_en' => 'Higher than usual'],
            ],
        ],
        [
            'key' => 'sleep',
            'type' => 'single',
            'required' => true,
            'label' => 'كيف كان نومك؟',
            'label_en' => 'How has your sleep been?',
            'options' => [
                ['value' => 'good', 'label' => 'جيد', 'label_en' => 'Good'],
                ['value' => 'interrupted', 'label' => 'متقطع', 'label_en' => 'Interrupted'],
                ['value' => 'short', 'label' => 'قليل', 'label_en' => 'Too short'],
            ],
        ],
        [
            'key' => 'note',
            'type' => 'text',
            'required' => false,
            'max' => 280,
            'label' => 'شي بتحب تحكيه لأخصائيتك؟',
            'label_en' => 'Is there anything you would like to tell your nutritionist?',
        ],
    ],

    /*
    | A submitted check-in is FLAGGED (and a checkin_flag alert opens) when any
    | answer matches: question key => the values that flag it.
    */
    'flag_rules' => [
        'adherence' => ['poor'],
        'barriers' => ['hunger', 'mood'],
        'appetite' => ['higher'],
    ],

    /** A pending check-in older than this many days is closed as expired (no alert). */
    'expire_after_days' => 7,

];
