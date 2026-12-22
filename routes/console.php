<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// BSB only reports today's messages: check every few minutes so none are missed.
// Needs `php artisan schedule:run` every minute (cron, or Windows Task Scheduler).
Schedule::command('bsb:poll')
    ->cron('*/' . max(1, min(59, (int) config('bsb.poll_minutes'))) . ' * * * *')
    ->withoutOverlapping(30);

// Stories (and their numbers) disappear 24 hours after they're posted: read them every hour.
Schedule::command('social:stories')
    ->cron('0 */' . max(1, min(23, intdiv((int) config('meta.stories_every_minutes'), 60) ?: 1)) . ' * * *')
    ->withoutOverlapping(60);

// Every account once a day. Hourly, so a server that was off at night catches up.
if (config('fetch.auto')) {
    Schedule::command('social:fetch')
        ->cron('0 ' . config('fetch.hour') . '-23 * * *')
        ->withoutOverlapping(360);
}

// Last week's report per company, on Mondays after that day's fetch. Hourly for the same reason.
if (config('assistant.reports.auto')) {
    Schedule::command('assistant:reports')
        ->cron('30 ' . config('assistant.reports.hour') . '-23 * * 1')
        ->withoutOverlapping(120);
}
