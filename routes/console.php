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
