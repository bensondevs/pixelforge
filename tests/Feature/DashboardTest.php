<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Generations\Models\Generation;

/**
 * The dashboard: one account's numbers, with nobody else's in them.
 *
 * Two things are pinned here beyond the props themselves. The first is that the page keeps *two*
 * equal-length windows, because a trend needs a baseline and a dashboard that showed only the current
 * window would leave the frontend to invent one. The second is that a day means what a day means on the
 * spend report - the day the generation finished - so the sum of the chart's columns is the same number
 * the card above it prints.
 *
 * Provider cost is absent on purpose: this page shows somebody their own spending, and what this site
 * paid to serve it is the admin report's business.
 */
beforeEach(function () {
    // Nothing on this page may reach out to Pixelforge: a dashboard render that asked the provider for
    // the rows it already has in its own database would be slow, wrong after a expiry, and billable.
    Http::preventStrayRequests();

    $this->withoutVite();
});

it('redirects a guest away from the dashboard', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

it('keeps an unverified user out of the dashboard', function () {
    $this->actingAs(User::factory()->unverified()->create())
        ->get(route('dashboard'))
        ->assertRedirect(route('verification.notice'));
});

it('reports the account\'s own activity for a default window of fourteen days', function () {
    $user = creditUser();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    // Every `created_at` is stated rather than left to the clock, because `lifetime.lastAskedAt` is the
    // newest of them and an assertion against `now()` would be a race with the row insert above it.
    Generation::factory()->count(2)->for($user, 'user')->succeeded()->create([
        'created_at' => $today->addMinutes(),
        'completed_at' => $today,
    ]);
    Generation::factory()->for($user, 'user')->failed()->create([
        'created_at' => $today->addMinutes(),
        'completed_at' => $today,
    ]);
    $asked = Generation::factory()->for($user, 'user')->queued()->create([
        'created_at' => $today->addMinutes(3),
    ]);

    // Outside the window but inside the one before it, which is the only reason `previous` exists. Both
    // timestamps move together: the day a row falls on is the day it finished, so a row backdated only
    // on `created_at` would still be counted today.
    Generation::factory()->for($user, 'user')->succeeded()->create([
        'created_at' => $today->subDays(20),
        'completed_at' => $today->subDays(20),
    ]);

    Generation::factory()->count(3)->succeeded()->create(['completed_at' => $today]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('range', 14)
            ->where('from', $today->subDays(13)->format('Y-m-d'))
            ->where('to', $today->format('Y-m-d'))
            ->has('activity', 14)
            ->where('activity.0.date', $today->subDays(13)->format('Y-m-d'))
            ->where('activity.13.date', $today->format('Y-m-d'))
            ->where('activity.13.succeeded', 2)
            ->where('activity.13.failed', 1)
            ->where('activity.13.chargedCents', 14)
            ->where('activity.13.charged', '$0.14')
            // An idle day is a row of zeros rather than a missing column, or the chart would draw a busy
            // fortnight out of a single afternoon.
            ->where('activity.5', [
                'date' => $today->subDays(8)->format('Y-m-d'),
                'succeeded' => 0,
                'failed' => 0,
                'chargedCents' => 0,
                'charged' => '$0.00',
            ])
            ->where('window', [
                'generations' => 4,
                'succeeded' => 2,
                'failed' => 1,
                'running' => 1,
                'chargedCents' => 14,
                'charged' => '$0.14',
            ])
            ->where('previous', [
                'generations' => 1,
                'succeeded' => 1,
                'failed' => 0,
                'running' => 0,
                'chargedCents' => 7,
                'charged' => '$0.07',
            ])
            ->where('lifetime.generations', 5)
            ->where('lifetime.chargedCents', 21)
            ->where('lifetime.charged', '$0.21')
            ->where('lifetime.lastAskedAt', $asked->created_at->format(DATE_ATOM))
            ->has('recent', 5)
            ->has('running', 1)
            ->where('running.0.status', 'queued')
            ->has('ledger', 1)
            ->where('ledger.0.label', 'Purchase')
            ->where('ledger.0.formattedAmount', '+$10.00'),
        );
});

it('answers with zeros rather than an error for an account that has generated nothing', function () {
    $user = creditUser(0);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('activity', 14)
            ->where('activity.13', [
                'date' => CarbonImmutable::now('UTC')->startOfDay()->format('Y-m-d'),
                'succeeded' => 0,
                'failed' => 0,
                'chargedCents' => 0,
                'charged' => '$0.00',
            ])
            ->where('window.generations', 0)
            ->where('window.chargedCents', 0)
            ->where('previous.generations', 0)
            ->where('lifetime', [
                'generations' => 0,
                'chargedCents' => 0,
                'charged' => '$0.00',
                'lastAskedAt' => null,
            ])
            ->has('recent', 0)
            ->has('running', 0)
            ->has('ledger', 0),
        );
});

it('shows the eight newest rows of its own account and five of its in-flight ones', function () {
    $user = creditUser();
    $others = User::factory()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    // Ten rows a minute apart, so "newest first" has one possible answer rather than whichever id the
    // database happened to reach first.
    $mine = collect(range(1, 10))->map(
        fn (int $index) => Generation::factory()->for($user, 'user')->succeeded()->create([
            'created_at' => $today->addMinutes($index),
            'completed_at' => $today->addMinutes($index),
        ]),
    );

    Generation::factory()->for($user, 'user')->count(6)->queued()->create(['created_at' => $today]);
    Generation::factory()->for($others, 'user')->count(4)->succeeded()->create(['completed_at' => $today]);

    // The eight newest of the ten, in that order - which is also the assertion that none of the four
    // foreign rows got in, since every uuid here is one this account created.
    $gallery = $mine->reverse()->take(8)->pluck('uuid')->values()->all();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('recent', 8)
            ->where('recent.0.uuid', $mine[9]->uuid)
            ->where('recent', fn ($rows): bool => collect($rows)->pluck('uuid')->all() === $gallery)
            // Six rows are in flight and the list shows five: the cap is a layout limit, and the count
            // beside the KPI is the truth, which is why both are on the page.
            ->has('running', 5)
            ->where('running.0.status', 'queued')
            ->where('window.generations', 16)
            ->where('window.running', 6)
            ->where('lifetime.generations', 16),
        );
});

it('carries five ledger rows, signed the way the credits page signs them', function () {
    $user = creditUser(0);

    foreach (range(1, 6) as $ignored) {
        app(TopUpCredits::class)($user, 100, 'purchase:' . Str::uuid());
    }

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('ledger', 5)
            ->where('ledger.0.type', 'top_up')
            ->where('ledger.0.formattedAmount', '+$1.00')
            ->where('ledger.0.createdAt', fn ($value): bool => is_string($value) && strtotime($value) !== false),
        );
});

it('narrows the window to a week when the page asks for one', function () {
    $user = creditUser();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($user, 'user')->succeeded()->create(['completed_at' => $today->subDays(10)]);
    Generation::factory()->for($user, 'user')->succeeded()->create(['completed_at' => $today]);

    $this->actingAs($user)
        ->get(route('dashboard', ['range' => 7]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('range', 7)
            ->where('from', $today->subDays(6)->format('Y-m-d'))
            ->has('activity', 7)
            ->where('activity.6.date', $today->format('Y-m-d'))
            // The row from ten days ago is outside a week and inside the window before it, so the chart
            // totals fourteen cents while the previous window holds the other seven.
            ->where('window.chargedCents', 7)
            ->where('previous.chargedCents', 7)
            ->where('lifetime.chargedCents', 14),
        );
});

it('refuses a window length it was never offered', function () {
    $this->actingAs(creditUser())
        ->get(route('dashboard', ['range' => 999]))
        ->assertRedirect()
        ->assertSessionHasErrors('range');

    $this->actingAs(creditUser())
        ->get(route('dashboard', ['range' => 'yesterday']))
        ->assertRedirect()
        ->assertSessionHasErrors('range');
});

it('builds the whole page without asking the provider anything', function () {
    $user = creditUser();
    Generation::factory()->for($user, 'user')->succeeded()->create();
    Generation::factory()->for($user, 'user')->queued()->create();
    Http::fake();

    $this->actingAs($user)->get(route('dashboard'))->assertOk();

    Http::assertNothingSent();
});
