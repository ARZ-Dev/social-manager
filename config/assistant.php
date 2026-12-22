<?php

/*
|--------------------------------------------------------------------------
| AI assistant (Claude, by Anthropic)
|--------------------------------------------------------------------------
|
| Answers questions about a company's figures. It can only read, through the
| lookups in App\Services\Assistant\Lookups; it never gets customers' messages,
| lead form entries or phone numbers from the database.
|
*/

return [
    // Create one at https://platform.claude.com. The page says so while it's missing.
    'api_key' => env('ANTHROPIC_API_KEY'),

    // Claude Opus 5.6 requires Anthropic to keep request data for 30 days.
    'model' => env('ASSISTANT_MODEL', 'claude-opus-5-6'),

    // How much the model thinks: low | medium | high | xhigh | max. More is slower and costs more.
    'effort' => env('ASSISTANT_EFFORT', 'medium'),

    // Longest answer per request, thinking included.
    'max_tokens' => 16000,

    // Requests to the model per question; the last one has to answer with what it has.
    'max_rounds' => 6,

    // Earlier questions and answers of the conversation sent along with a new one.
    'history' => 6,

    // Longest question, in characters.
    'max_question' => 2000,

    // Seconds to wait for one request.
    'timeout' => 120,

    // An answer still not there after this many minutes has failed (e.g. the server restarted).
    'stale_minutes' => 10,

    // What a company may spend per calendar month, in USD, unless it has its own limit (AI usage page).
    'monthly_limit' => (float) env('ASSISTANT_MONTHLY_LIMIT', 10),

    // USD per million tokens: input, cache write (5 min), cache read, output.
    // From https://platform.claude.com/docs/en/about-claude/pricing on 22 December 2026.
    'prices' => [
        'claude-opus-5-6' => [4, 5, 0.20, 20],
        'claude-opus-5-5' => [4, 5, 0.20, 20],
        'claude-opus-5' => [5, 6.25, 0.50, 25],
        'claude-opus-4-8' => [5, 6.25, 0.50, 25],
        'claude-sonnet-5-6' => [2, 2.50, 0.10, 10],
        'claude-sonnet-5-5' => [2, 2.50, 0.10, 10],
        'claude-sonnet-5' => [2, 2.50, 0.20, 10],
        'claude-haiku-5-5' => [0.50, 0.625, 0.05, 2.50], // the price above 100,000 tokens; less below
        'other' => [10, 12.50, 1, 50], // not listed: the most a current model costs
    ],

    // Weekly report per company, written on Mondays about the week before (needs `schedule:run`).
    'reports' => [
        'auto' => (bool) env('ASSISTANT_REPORTS', true),
        'hour' => max(0, min(23, (int) env('ASSISTANT_REPORTS_HOUR', 6))), // from this hour on, after the daily fetch
        'tries' => 3,
    ],
];
