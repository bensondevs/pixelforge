<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Support\UserGenerationQuery;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The read side of the history page and the dashboard, where two numbers have to agree.
 *
 * A page that lists one user's generations and prints a spent-total beside them is making a promise
 * that both came from the same filter. These tests hold that promise, and hold the line that another
 * user's rows never appear in either number.
 *
 * The dashboard reads add a second promise: a day means the same thing here as it does on the spend
 * report and in the reconciliation, because a chart whose day boundary drifted from the report's would
 * read like a billing error that only one of the two pages can see. Every money figure below is pinned
 * against the factory's own succeeded state - seven cents a row - and every unfinished row is pinned as
 * contributing nothing, because a hold is not a charge yet.
 */
it('lists a user their own generations, newest first', function () {
    $user = User::factory()->create();
    $older = Generation::factory()->for($user, 'user')->succeeded()->create();
    $newer = Generation::factory()->for($user, 'user')->succeeded()->create();
    Generation::factory()->for(User::factory()->create(), 'user')->succeeded()->create();

    $page = (new UserGenerationQuery)->paginate($user);

    expect($page->pluck('id')->all())->toBe([$newer->id, $older->id])
        ->and($page->total())->toBe(2);
});

it('keeps the total and the page describing the same rows', function () {
    $user = User::factory()->create();
    Generation::factory()->count(2)->for($user, 'user')->succeeded()->create();
    Generation::factory()->for($user, 'user')->queued()->create();

    $query = new UserGenerationQuery;

    // The queued row is held, not charged, so it must not move the sum either way.
    expect($query->chargedCents($user))->toBe($query->chargedCents($user, [GenerationStatus::Succeeded]))
        ->and($query->chargedCents($user))->toBe(14)
        ->and($query->paginate($user, [GenerationStatus::Queued])->total())->toBe(1);
});

it('treats an empty status filter as no filter at all', function () {
    $user = User::factory()->create();
    Generation::factory()->for($user, 'user')->queued()->create();
    Generation::factory()->for($user, 'user')->failed()->create();

    expect((new UserGenerationQuery)->paginate($user, [])->total())->toBe(2)
        ->and((new UserGenerationQuery)->paginate($user, [GenerationStatus::Failed])->total())->toBe(1);
});

it('reports one row per day in a window, idle days included', function () {
    $user = User::factory()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($user, 'user')->succeeded()->create(['completed_at' => $today]);

    $activity = (new UserGenerationQuery)->dailyActivity($user, $today->subDays(2), $today);

    // A gap in the data is not a gap in the axis: an idle day has to come back as a zero row or the
    // chart would draw three columns for a fourteen-day window and the reader would see busy weeks
    // where the account did nothing.
    expect($activity)->toHaveCount(3)
        ->and(array_column($activity, 'date'))->toBe([
            $today->subDays(2)->format('Y-m-d'),
            $today->subDays(1)->format('Y-m-d'),
            $today->format('Y-m-d'),
        ])
        ->and($activity[0])->toBe([
            'date' => $today->subDays(2)->format('Y-m-d'),
            'succeeded' => 0,
            'failed' => 0,
            'chargedCents' => 0,
            'charged' => '$0.00',
        ])
        ->and($activity[2])->toBe([
            'date' => $today->format('Y-m-d'),
            'succeeded' => 1,
            'failed' => 0,
            'chargedCents' => 7,
            'charged' => '$0.07',
        ]);
});

it('counts a day on the day the generation finished, not the day it was asked for', function () {
    $user = User::factory()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($user, 'user')->succeeded()->create([
        'created_at' => $today->subHours(4),
        'completed_at' => $today->addHours(2),
    ]);

    $activity = (new UserGenerationQuery)->dailyActivity($user, $today->subDay(), $today);

    expect($activity[0]['succeeded'])->toBe(0)
        ->and($activity[1]['succeeded'])->toBe(1)
        ->and($activity[1]['chargedCents'])->toBe(7);
});

it('splits a day between finished and refused rows, and charges only the finished ones', function () {
    $user = User::factory()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($user, 'user')->succeeded()->create(['completed_at' => $today]);
    Generation::factory()->for($user, 'user')->failed()->create(['completed_at' => $today]);
    Generation::factory()->for($user, 'user')->queued()->create(['created_at' => $today]);

    $activity = (new UserGenerationQuery)->dailyActivity($user, $today, $today);

    // The queued row belongs to neither bucket: it has no outcome to plot and no captured cents, so a
    // day that shows one succeeded and one failed says exactly what finished.
    expect($activity[0]['succeeded'])->toBe(1)
        ->and($activity[0]['failed'])->toBe(1)
        ->and($activity[0]['chargedCents'])->toBe(7);
});

it('totals a window, counting what is still in flight separately from what finished', function () {
    $user = User::factory()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->count(2)->for($user, 'user')->succeeded()->create(['completed_at' => $today]);
    Generation::factory()->for($user, 'user')->failed()->create(['completed_at' => $today]);
    Generation::factory()->for($user, 'user')->queued()->create(['created_at' => $today]);
    Generation::factory()->for($user, 'user')->create(['status' => GenerationStatus::Submitting, 'created_at' => $today]);
    Generation::factory()->for($user, 'user')->create(['status' => GenerationStatus::Processing, 'created_at' => $today]);

    expect((new UserGenerationQuery)->totals($user, $today, $today))->toBe([
        'generations' => 6,
        'succeeded' => 2,
        'failed' => 1,
        'running' => 3,
        'chargedCents' => 14,
        'charged' => '$0.14',
    ]);
});

it('reads the whole account when a total is asked for without a window', function () {
    $user = User::factory()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($user, 'user')->succeeded()->create(['completed_at' => $today]);
    Generation::factory()->for($user, 'user')->succeeded()->create(['completed_at' => $today->subDays(40)]);

    $query = new UserGenerationQuery;

    // The windowed total is the number beside the chart; the unbounded one is the account. Both come
    // from one method so a caller cannot get a window that silently means everything.
    expect($query->totals($user, $today, $today)['generations'])->toBe(1)
        ->and($query->totals($user))->toMatchArray(['generations' => 2, 'chargedCents' => 14]);
});

it('answers a lifetime for an account that has never generated anything', function () {
    $user = User::factory()->create();

    expect((new UserGenerationQuery)->lifetime($user))->toBe([
        'generations' => 0,
        'chargedCents' => 0,
        'charged' => '$0.00',
        'lastAskedAt' => null,
    ]);
});

it('dates a lifetime by the newest row the account actually has', function () {
    $user = User::factory()->create();
    $asked = CarbonImmutable::now('UTC')->startOfDay()->subHours(3);

    Generation::factory()->for($user, 'user')->succeeded()->create([
        'created_at' => $asked,
        'completed_at' => $asked->addMinutes(2),
    ]);

    expect((new UserGenerationQuery)->lifetime($user))->toMatchArray([
        'generations' => 1,
        'chargedCents' => 7,
        'lastAskedAt' => $asked->format(DATE_ATOM),
    ]);
});

it('lists recent generations newest first and stops at the limit', function () {
    $user = User::factory()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    $oldest = Generation::factory()->for($user, 'user')->succeeded()->create(['created_at' => $today->subDays(2)]);
    $middle = Generation::factory()->for($user, 'user')->succeeded()->create(['created_at' => $today->subDay()]);
    $newest = Generation::factory()->for($user, 'user')->queued()->create(['created_at' => $today]);

    $query = new UserGenerationQuery;

    expect(array_map(static fn (Generation $g): int => $g->id, $query->recent($user)))->toBe([$newest->id, $middle->id, $oldest->id])
        ->and(array_map(static fn (Generation $g): int => $g->id, $query->recent($user, 2)))->toBe([$newest->id, $middle->id]);
});

it('lists what is still in flight and nothing that already finished', function () {
    $user = User::factory()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    $queued = Generation::factory()->for($user, 'user')->queued()->create(['created_at' => $today->subMinutes(9)]);
    $submitting = Generation::factory()->for($user, 'user')->create([
        'status' => GenerationStatus::Submitting,
        'created_at' => $today,
    ]);
    Generation::factory()->for($user, 'user')->succeeded()->create(['created_at' => $today]);
    Generation::factory()->for($user, 'user')->failed()->create(['created_at' => $today]);

    // Newest first, because this is the same list the reader scans for "did mine get stuck": the row
    // they just asked for is the one they are looking at.
    expect(array_map(static fn (Generation $g): int => $g->id, (new UserGenerationQuery)->running($user)))->toBe([
        $submitting->id,
        $queued->id,
    ]);
});

it('keeps the rows of another account out of every dashboard read', function () {
    $mine = User::factory()->create();
    $theirs = User::factory()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($mine, 'user')->succeeded()->create(['completed_at' => $today]);
    Generation::factory()->for($mine, 'user')->queued()->create(['created_at' => $today]);
    Generation::factory()->for($theirs, 'user')->succeeded()->count(3)->create(['completed_at' => $today]);
    Generation::factory()->for($theirs, 'user')->queued()->create(['created_at' => $today]);

    $query = new UserGenerationQuery;

    expect($query->dailyActivity($mine, $today, $today))->toHaveCount(1)
        ->and($query->dailyActivity($mine, $today, $today)[0]['succeeded'])->toBe(1)
        ->and($query->totals($mine, $today, $today))->toMatchArray(['generations' => 2, 'chargedCents' => 7])
        ->and($query->lifetime($mine))->toMatchArray(['generations' => 2, 'chargedCents' => 7])
        ->and($query->recent($mine))->toHaveCount(2)
        ->and($query->running($mine))->toHaveCount(1)
        ->and($query->recent($mine)[0]->user_id)->toBe($mine->id)
        ->and($query->running($mine)[0]->user_id)->toBe($mine->id);
});
