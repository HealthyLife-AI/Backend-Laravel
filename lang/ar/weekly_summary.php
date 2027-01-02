<?php

// The sentences WeeklySummaryService writes itself: the first of every weekly summary, and the whole note when the
// model is not asked or its answer is refused. For the nutritionist, never the patient.
return [
    'none_logged' => 'لم تُسجَّل أي وجبات هذا الأسبوع.',
    'logged' => 'سُجّلت وجبات في :logged من :days هذا الأسبوع.',
    'too_little' => 'لا توجد بيانات كافية للحكم على الالتزام بالخطة.',
    'share' => ':percent% من الأصناف المسجّلة كانت ضمن الخطة (:on من :total).',
    'share_of_logged_days' => 'لا تشمل هذه النسبة الأيام التي لم يُسجَّل فيها شيء.',
    'nothing_before' => 'لا توجد بيانات كافية من الأسبوع السابق للمقارنة.',
    'lower' => 'يمثّل ذلك تراجعًا بمقدار :points نقطة عن الأسبوع السابق (:previous%).',
    'higher' => 'يمثّل ذلك ارتفاعًا بمقدار :points نقطة عن الأسبوع السابق (:previous%).',
    'same' => 'وهي النسبة نفسها في الأسبوع السابق.',
    'stopped' => 'لم يُسجَّل شيء منذ عدة أيام حتى وقت إعداد هذا الملخص.',
    'weight_same' => 'لم يتغيّر الوزن بين أول قياس وآخر قياس هذا الأسبوع.',
    'weight_down' => 'انخفض الوزن :kg كجم بين أول قياس وآخر قياس هذا الأسبوع.',
    'weight_up' => 'ارتفع الوزن :kg كجم بين أول قياس وآخر قياس هذا الأسبوع.',
];
