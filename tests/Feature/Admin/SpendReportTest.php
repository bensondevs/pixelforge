<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Pixelforge\Models\UsageCheck;

/**
 * The operator's spend report, and the admin flag that opens it.
 *
 * Every number here is pinned against the factory's own succeeded state: seven cents charged against
 * $0.055370000 of provider cost, so a day of three is 21 cents against 166110000 nanodollars and a
 * profit of four cents once the day's cost is rounded up as a whole. The rounding is deliberately
 * checked at the day, not per row: summing rounded rows is how a report drifts away from the bill.
 *
 * The two halves of the commit are the report and who may see it. `is_admin` is the only gate on the
 * only page that reads everybody's money, so it is pinned as not-fillable - the profile form must not
 * be able to promote the person using it.
 *
 * The third half is the provider's own account of the same days. It arrives from `pixelforge_usage_checks`
 * and never from the network: the page is opened by a human at a desk, and a render that fetched a bill
 * would be slow, uncached and blank for anyone whose key is missing.
 */
beforeEach(function () {
    // The suite has no built vite manifest, so blade cannot resolve the page's assets. The page itself
    // is asserted by path below, which is what pins these props to `admin/SpendReport.vue`.
    $this->withoutVite();
});

/**
 * One kept comparison, written the way the reconcile command writes it.
 */
function reconciled(string $date, int $providerNanodollars, int $recordedNanodollars, ?string $checkedAt = null): UsageCheck
{
    return UsageCheck::create([
        'date' => $date,
        'provider_generations' => 3,
        'provider_cost_nanodollars' => $providerNanodollars,
        'recorded_cost_nanodollars' => $recordedNanodollars,
        'drift_nanodollars' => $providerNanodollars - $recordedNanodollars,
        'provider_tokens' => [
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
        ],
        'checked_at' => $checkedAt ?? CarbonImmutable::now('UTC')->toDateTimeString(),
    ]);
}

it('redirects a guest and refuses a signed-in user who is not an admin', function () {
    $this->get(route('admin.report'))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create())->get(route('admin.report'))->assertForbidden();
});

it('sends an unverified admin to the verification notice, because the route group runs in order', function () {
    $admin = User::factory()->admin()->unverified()->create();

    $this->actingAs($admin)->get(route('admin.report'))->assertRedirect(route('verification.notice'));
});

it('totals what this app charged against what the provider cost, per UTC day', function () {
    $admin = User::factory()->admin()->create();
    $reporter = User::factory()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today->addHours(9)]);
    Generation::factory()->for($admin, 'user')->succeeded()->create([
        'completed_at' => $today->addHours(23)->addMinutes(59)->addSeconds(59),
    ]);
    Generation::factory()->for($reporter, 'user')->succeeded()->create(['completed_at' => $today->addHours(11)]);
    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today->subDay()->addHours(8)]);

    $this->actingAs($admin)
        ->get(route('admin.report'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/SpendReport')
            ->has('days', 2)
            ->where('days.0.date', $today->subDay()->format('Y-m-d'))
            ->where('days.0.generations', 1)
            ->where('days.0.chargedCents', 7)
            ->where('days.0.charged', '$0.07')
            ->where('days.0.providerCostNanodollars', 55_370_000)
            ->where('days.0.providerCostUsd', '0.055370000')
            ->where('days.0.profitCents', 1)
            ->where('days.0.profit', '$0.01')
            ->where('days.1.date', $today->format('Y-m-d'))
            ->where('days.1.generations', 3)
            ->where('days.1.chargedCents', 21)
            ->where('days.1.charged', '$0.21')
            ->where('days.1.providerCostNanodollars', 166_110_000)
            ->where('days.1.profitCents', 4)
            ->has('users', 2)
            ->where('users.0.id', $admin->getKey())
            ->where('users.0.name', $admin->name)
            ->where('users.0.email', $admin->email)
            ->where('users.0.generations', 3)
            ->where('users.0.chargedCents', 21)
            ->where('users.0.profitCents', 4)
            ->where('users.1.id', $reporter->getKey())
            ->where('users.1.generations', 1)
            ->where('users.1.chargedCents', 7)
            ->where('totals.generations', 4)
            ->where('totals.chargedCents', 28)
            ->where('totals.charged', '$0.28')
            ->where('totals.providerCostNanodollars', 221_480_000)
            ->where('totals.profitCents', 5)
            ->where('from', $today->subDays(29)->format('Y-m-d'))
            ->where('to', $today->format('Y-m-d')),
        );
});

it('counts a generation on the UTC day it finished, not the day it was asked for', function () {
    $admin = User::factory()->admin()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($admin, 'user')->succeeded()->create([
        'created_at' => $today->subHours(4),
        'submitted_at' => $today->subHours(4),
        'started_at' => $today->addMinutes(30),
        'completed_at' => $today->addHours(2),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('days', 1)
            ->where('days.0.date', $today->format('Y-m-d'))
            ->where('days.0.generations', 1),
        );
});

it('falls back to the day the row was written when no provider timestamp arrived', function () {
    $admin = User::factory()->admin()->create();
    $written = CarbonImmutable::now('UTC')->startOfDay()->subDays(3);

    Generation::factory()->for($admin, 'user')->succeeded()->create([
        'created_at' => $written,
        'completed_at' => null,
        'settled_at' => null,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('days', 1)
            ->where('days.0.date', $written->format('Y-m-d'))
            ->where('days.0.generations', 1)
            ->where('days.0.chargedCents', 7),
        );
});

it('leaves rows that never settled, and rows that failed, out of the money', function () {
    $admin = User::factory()->admin()->create();

    Generation::factory()->for($admin, 'user')->failed()->create();
    Generation::factory()->for($admin, 'user')->queued()->create();
    Generation::factory()->for($admin, 'user')->create(['status' => GenerationStatus::Submitting]);

    $this->actingAs($admin)
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('days', 0)
            ->has('users', 0)
            ->where('totals.generations', 0)
            ->where('totals.chargedCents', 0)
            ->where('totals.providerCostNanodollars', 0)
            ->where('totals.profitCents', 0)
            ->where('totals.charged', '$0.00'),
        );
});

it('defaults to the last thirty UTC days and leaves older spend off the page', function () {
    $admin = User::factory()->admin()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today]);
    Generation::factory()->for($admin, 'user')->succeeded()->create([
        'completed_at' => $today->subDays(29),
    ]);
    Generation::factory()->for($admin, 'user')->succeeded()->create([
        'completed_at' => $today->subDays(30)->subSeconds(1),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('days', 2)
            ->where('totals.generations', 2)
            ->where('from', $today->subDays(29)->format('Y-m-d')),
        );
});

it('narrows to the window the operator asked for', function () {
    $admin = User::factory()->admin()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today->subDays(20)]);
    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today->subDays(10)]);

    $this->actingAs($admin)
        ->get(route('admin.report', [
            'from' => $today->subDays(12)->format('Y-m-d'),
            'to' => $today->subDays(8)->format('Y-m-d'),
        ]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('days', 1)
            ->where('days.0.date', $today->subDays(10)->format('Y-m-d'))
            ->where('totals.generations', 1)
            ->where('from', $today->subDays(12)->format('Y-m-d'))
            ->where('to', $today->subDays(8)->format('Y-m-d')),
        );
});

it('puts what the provider says it billed beside the day it billed', function () {
    $admin = User::factory()->admin()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today]);
    reconciled($today->format('Y-m-d'), 169_080_000, 100_000_000);

    $this->actingAs($admin)
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('reconciliation.days', 1)
            ->where('reconciliation.days.0.date', $today->format('Y-m-d'))
            ->where('reconciliation.days.0.providerGenerations', 3)
            ->where('reconciliation.days.0.providerCostNanodollars', 169_080_000)
            ->where('reconciliation.days.0.providerCostUsd', '0.169080000')
            ->where('reconciliation.days.0.recordedCostNanodollars', 100_000_000)
            ->where('reconciliation.days.0.recordedCostUsd', '0.100000000')
            ->where('reconciliation.days.0.driftNanodollars', 69_080_000)
            // The signed difference, spelled the way the command spells it: this is what an operator
            // reads, and a drift that lost its sign would turn a finding into a clean row.
            ->where('reconciliation.days.0.driftUsd', '0.069080000'),
        );
});

it('reconciles only the days inside the window and dates the run by its newest look', function () {
    $admin = User::factory()->admin()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today]);
    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today->subDays(40)]);

    reconciled($today->subDays(40)->format('Y-m-d'), 1_000_000, 1_000_000, '2026-01-01 00:20:00');
    reconciled($today->format('Y-m-d'), 169_080_000, 100_000_000, '2026-01-02 00:20:03');

    $this->actingAs($admin)
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            // A day outside the window is not this report's business, and a `lastCheckedAt` taken from
            // the first row rather than the newest would understate how stale the numbers are.
            ->has('reconciliation.days', 1)
            ->where('reconciliation.days.0.date', $today->format('Y-m-d'))
            ->where('reconciliation.lastCheckedAt', '2026-01-02T00:20:03+00:00'),
        );
});

it('keeps a day it never reconciled in the spend table and out of the reconciliation', function () {
    $admin = User::factory()->admin()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today]);
    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today->subDay()]);

    $this->actingAs($admin)
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            // The absence is the answer: a day with no check has not been compared, which is a different
            // statement from a comparison that found nothing. A zero-filled row would make both tables
            // agree by construction and teach nobody to look for the check.
            ->has('days', 2)
            ->has('reconciliation.days', 0)
            ->where('reconciliation.lastCheckedAt', null),
        );
});

it('reads the provider bill out of the table instead of going to fetch it', function () {
    $admin = User::factory()->admin()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Generation::factory()->for($admin, 'user')->succeeded()->create(['completed_at' => $today]);
    reconciled($today->format('Y-m-d'), 169_080_000, 169_080_000);

    Http::fake();

    $this->actingAs($admin)
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('reconciliation.days.0.driftNanodollars', 0)
            ->where('reconciliation.days.0.driftUsd', '0.000000000'),
        );

    // Nothing on this page may reach the network, and the way to prove it is to have a faked client
    // standing by that nobody spoke to.
    Http::assertNothingSent();
});

it('refuses a window that runs backwards instead of guessing which one was meant', function () {
    $admin = User::factory()->admin()->create();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    $this->actingAs($admin)
        ->get(route('admin.report', [
            'from' => $today->format('Y-m-d'),
            'to' => $today->subDay()->format('Y-m-d'),
        ]))
        ->assertRedirect()
        ->assertSessionHasErrors('from');
});

it('refuses an endpoint that is not a date at all', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->get(route('admin.report', ['from' => 'last tuesday-ish']))
        ->assertRedirect()
        ->assertSessionHasErrors('from');

    $this->actingAs($admin)
        ->get(route('admin.report', ['to' => '2026-13-45']))
        ->assertRedirect()
        ->assertSessionHasErrors('to');
});

it('marks a new account as nobody special and keeps the flag out of mass assignment', function () {
    $user = User::factory()->create();

    expect($user->isAdmin())->toBeFalse()
        ->and($user->fresh()->is_admin)->toBeFalse()
        ->and(User::factory()->admin()->create()->isAdmin())->toBeTrue();

    $user->fill(['is_admin' => true]);

    // Not staged, not merely cast: the key never reached the attribute array at all.
    expect($user->isAdmin())->toBeFalse()
        ->and($user->isDirty('is_admin'))->toBeFalse();
});

it('shares the admin flag on the page, which is the only way the sidebar can know whether to offer the row', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.user.is_admin', true));

    // `fresh()` on purpose: actingAs() hands the guard the model in memory, and a factory-created one
    // has no is_admin attribute at all, because false came from the column default rather than from
    // an insert. A real request resolves the user from the database and always carries the key, and
    // this is the case where silently dropping it would mean a sidebar row that never disappears.
    $this->actingAs(User::factory()->create()->fresh())
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.user.is_admin', false));
});

it('lets an admin reach a generation belonging to someone else, which is what the bypass is for', function () {
    $admin = User::factory()->admin()->create();
    $generation = Generation::factory()->for(User::factory()->create(), 'user')->create();

    $this->actingAs($admin)
        ->get(route('generations.show', $generation))
        ->assertOk();

    $this->actingAs(User::factory()->create())
        ->get(route('generations.show', $generation))
        ->assertForbidden();
});
