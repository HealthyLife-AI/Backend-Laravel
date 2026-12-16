<?php

return [

    /*
    |--------------------------------------------------------------------------
    | General API rate limit (AppServiceProvider, 'api')
    |--------------------------------------------------------------------------
    |
    | Requests a minute per signed-in user, or per IP when nobody is signed in.
    | Nutritionists get their own ceiling (FE-16): the dashboard's patient page
    | alone makes about 26 calls, so going through a few patients a minute hit
    | 120 and the pages showed empty states. The paid and sensitive routes keep
    | their own, much lower named limiters whatever this says.
    |
    */

    'api_per_minute' => 120,

    'nutritionist_api_per_minute' => (int) env('API_RATE_NUTRITIONIST_PER_MINUTE', 600),

];
