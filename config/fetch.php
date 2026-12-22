<?php

/*
|--------------------------------------------------------------------------
| Automatic daily fetch (social:fetch)
|--------------------------------------------------------------------------
|
| Fetches every Facebook, Instagram, Meta Ads and Google Ads account once a
| day. Needs `php artisan schedule:run` every minute, like the BSB check.
|
*/

return [
    'auto' => (bool) env('FETCH_AUTO', true),

    // From this hour on (0-23, in APP_TIMEZONE). If the server was off then, it runs once it's back.
    'hour' => max(0, min(23, (int) env('FETCH_AUTO_HOUR', 3))),

    // Pages and Instagram: re-read this many days, as posts keep collecting likes and comments.
    // Ad accounts keep the length of their last fetch, because the Ads tab's totals cover that period.
    'days' => max(3, (int) env('FETCH_AUTO_DAYS', 14)),

    // Tries per account per day.
    'tries' => 3,
];
