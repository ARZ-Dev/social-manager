<?php

/*
|--------------------------------------------------------------------------
| Google Ads integration
|--------------------------------------------------------------------------
|
| Each company enters its own developer token and Google Cloud OAuth client
| in Companies > Edit. Google retires an API version about a year after its
| release: when it does, raise GOOGLE_ADS_API_VERSION.
|
*/

return [
    'api_version' => env('GOOGLE_ADS_API_VERSION', 'v26'),

    // Read-only access to Google Ads reports. (Google has no narrower scope.)
    'scopes' => ['https://www.googleapis.com/auth/adwords'],

    // Splits shown in the Ads tab, in menu order (name => dimension, see
    // SocialAdBreakdown::label(); 'named' segments end in "|<id>").
    'breakdowns' => [
        'age' => 'age',
        'gender' => 'gender',
        'country' => 'country',
        'region' => 'region',
        'city' => 'city',
        'device' => 'device_platform',
        'network' => 'network',
        'hour' => 'hour',
        'day_of_week' => 'day_of_week',
        'ad_group' => 'named',
        'ad' => 'named',
        'keyword' => 'named',
        'search_term' => 'text',
        'conversion_action' => 'text',
        'landing_page' => 'text',
    ],

    // Client accounts listed under a manager account when connecting: how many levels down.
    'max_client_level' => (int) env('GOOGLE_ADS_MAX_CLIENT_LEVEL', 2),
];
