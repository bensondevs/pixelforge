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
