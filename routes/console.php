<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Pixelforge publishes its rates and warns that they change, so the table every estimate is priced
// from is refreshed from the provider rather than deployed. withoutOverlapping() matters: the refresh
// makes a request, and a slow endpoint against a ten minute cadence would otherwise pile attempts up
// on top of each other and cache whichever finished last.
Schedule::command('pixelforge:refresh-pricing')->everyTenMinutes()->withoutOverlapping();

// Pixelforge documents webhook deliveries as at-least-once, which leaves generations that never got an
// answer held against credits nobody can spend. Every minute is short next to a user waiting on a
// picture, and the command's own stale window is what keeps that cadence to one request per stuck
// generation rather than one per generation. withoutOverlapping() because a run against a slow api can
// outlast a minute, and two writers polling the same row is the race the locking inside it exists to avoid.
Schedule::command('generations:sync-stale')->everyMinute()->withoutOverlapping();

// The provider's bill is the one number here this app cannot recompute, and it arrives a day late, so the
// comparison runs once daily, just after the UTC day has closed - and its findings land in
// `pixelforge_usage_checks` for the admin spend report to read. `timezone('UTC')` is written down rather
// than inherited: the window is a UTC day boundary everywhere else in this feature, and an APP_TIMEZONE
// change must not silently shift when it is read. The `when()` guard is for the install that has no key
// at all, which cannot read a bill and would otherwise log a "usage could not be read" failure every
// night; a configured one still exits non-zero on drift, which is the point of a check.
Schedule::command('pixelforge:reconcile-usage')
    ->dailyAt('00:20')
    ->timezone('UTC')
    ->when(fn (): bool => filled(config('ai.providers.pixelforge.key')))
    ->withoutOverlapping();
