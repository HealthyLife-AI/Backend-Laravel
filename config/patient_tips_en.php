<?php

/*
|--------------------------------------------------------------------------
| Ready-made patient tips, in English
|--------------------------------------------------------------------------
|
| patient_tips.php line for line, for a nutritionist who reads the dashboard
| in English: change a line there and here together. Offered the same way, as
| chips whose text she can edit before saving.
|
| PENDING CLINICAL REVIEW: the translation has not been read by a nutritionist.
|
*/

$diabetes = [
    'Do some light exercise regularly, such as walking.',
    'Check your blood sugar before and after meals.',
    'Keep to the foods and snacks allowed in your plan.',
];

return [

    'general' => [
        'Try to stay calm, and set aside time every day for breathing exercises.',
    ],

    'diabetes_type1' => $diabetes,
    'diabetes_type2' => $diabetes,
    'gestational_diabetes' => $diabetes,
    'insulin_resistance' => $diabetes,
    'prediabetes' => $diabetes,

    'celiac' => [
        'Avoid wheat, barley and rye and anything made from them, and read the label on every packaged product.',
        'Watch out for cross-contamination: use separate utensils and surfaces when you prepare your food.',
        'Make sure you get enough iron, calcium and vitamin D, and keep up with the regular tests your doctor asks for.',
    ],

    'fluid_retention' => [
        'Cut down on salt, processed and tinned foods, and pickles.',
        'Drink water regularly, as your nutritionist advises, and do not cut down on water on your own.',
        'Move your legs, and raise them when you sit for a long time.',
    ],

    'hypertension' => [
        'Cut down on salt and processed foods, and choose natural, fresh food.',
        'Watch out for hidden salt: ready-made chicken stock, tinned foods, pickles, white cheese, cola and energy drinks.',
        'Eat less red meat.',
    ],

];
