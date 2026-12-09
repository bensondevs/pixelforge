<?php

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;

/**
 * When the provider's bill gets compared with ours.
 *
 * `pixelforge:reconcile-usage` is the only thing that notices a difference between what Pixelforge
 * charged and what this installation wrote down, and it can only notice one that has finished arriving:
 * the api's usage rows are keyed by UTC day, so a run before midnight is a comparison of a day that is
 * still being spent. The schedule is therefore part of the check's meaning rather than an operational
 * detail, and this file is where it stops being a line nobody reads until the morning it mattered.
 */

/**
 * The reconcile event, registered the way a cron-launched process would register it.
 *
 * The schedule is built by reading `routes/console.php`, and a `when()` guard is evaluated while that
 * file is read - so the events the test framework bootstrapped before this test started say nothing
 * about the config set two lines above. Dropping that instance and re-reading the file is what a fresh
 * php process does, and it leaves exactly one event per scheduled command to assert against.
 */
function reconciliationEvent(): Event
{
    ScheduleFacade::clearResolvedInstance(Schedule::class);
    app()->forgetInstance(Schedule::class);
    require base_path('routes/console.php');

    $found = array_values(array_filter(
        app(Schedule::class)->events(),
        static fn (Event $event): bool => str_contains($event->command, 'pixelforge:reconcile-usage'),
    ));

    expect($found)->toHaveCount(1);

    return $found[0];
}

it('compares the bills once the utc day has closed', function () {
    config()->set('ai.providers.pixelforge.key', 'pk_live_0123456789abcdef');

    $event = reconciliationEvent();

    expect($event->getExpression())->toBe('20 0 * * *')
        // Named rather than inherited: the window this command compares is a UTC day boundary
        // everywhere else in the feature, and an APP_TIMEZONE change must not move when it is read.
        ->and($event->timezone)->toBe('UTC')
        ->and($event->withoutOverlapping)->toBeTrue();

    // Due at the minute it says, and only at that minute - an expression this test never reads would
    // happily pass with `hourly()`.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 00:20:00', 'UTC'));

    expect($event->isDue(app()))->toBeTrue()
        // `filtersPass()` is the check `schedule:run` makes before it launches anything, which is where a
        // configured install has to differ from one that never got a key.
        ->and($event->filtersPass(app()))->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2026-12-10 01:20:00', 'UTC'));

    expect($event->isDue(app()))->toBeFalse();
});

it('stays quiet on a machine that has no pixelforge key', function () {
    config()->set('ai.providers.pixelforge.key', null);

    $event = reconciliationEvent();

    $this->travelTo(CarbonImmutable::parse('2026-12-10 00:20:00', 'UTC'));

    // An unconfigured install cannot read the provider's bill, and a scheduled command that fails on
    // the network every night is noise that trains nobody to read the failures that matter. The event is
    // still registered and still due - the guard is a filter, not a skipped registration - so the proof
    // it never runs is the check the scheduler itself makes before launching it.
    expect($event->isDue(app()))->toBeTrue()
        ->and($event->filtersPass(app()))->toBeFalse();
});
