<?php

use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Generations\Models\Generation;

/**
 * The credits page, the till, and the balance every page shares.
 *
 * Buying is fake in this build - there is no payment provider, so `credits.store` mints the credits
 * directly - which makes the validation band the only thing between a typo and a five-figure balance.
 * The ledger rows are asserted as the page will render them: newest first, signed amounts, and the
 * generation a hold belongs to, because "why is $0.16 missing?" is the first question a user asks.
 */
beforeEach(function () {
    // These tests read props, never markup, and no Vite manifest is built for the test run - so the
    // asset resolution the blade root does is stubbed rather than waited for.
    $this->withoutVite();
});

it('redirects a guest to the login page', function () {
    $this->get(route('credits.index'))->assertRedirect(route('login'));

    $this->post(route('credits.store'), ['amount_cents' => 1_000])->assertRedirect(route('login'));
});

it('opens the till to an account that never clicked a verification email', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get(route('credits.index'))->assertOk();

    $this->actingAs($user)
        ->post(route('credits.store'), ['amount_cents' => 1_000])
        ->assertRedirect(route('credits.index'))
        ->assertSessionHasNoErrors();

    expect($user->refresh()->getCreditBalance()->available())->toBe(1_000);
});

it('shows the balance and the ledger, newest first, with a hold tied to its generation', function () {
    $user = creditUser(1_000);
    app(TopUpCredits::class)($user, 500, 'purchase:' . Str::uuid(), 'Bought 500 credits');

    $generation = Generation::factory()->for($user, 'user')->create();
    app(HoldCredits::class)(
        user: $user,
        amountCents: 16,
        idempotencyKey: "{$generation->uuid}:hold",
        generationId: (int) $generation->getKey(),
    );

    $this->actingAs($user)
        ->get(route('credits.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('credits/Index')
            ->where('balance.balanceCents', 1_484)
            ->where('balance.formatted', '$14.84')
            ->where('balance.reservedCents', 16)
            ->where('balance.low', false)
            ->has('entries', 3)
            ->where('entries.0.type', 'hold')
            ->where('entries.0.label', 'Hold')
            ->where('entries.0.amountCents', -16)
            ->where('entries.0.formattedAmount', '-$0.16')
            ->where('entries.0.generationId', $generation->getKey())
            ->where('entries.1.type', 'top_up')
            ->where('entries.1.amountCents', 500)
            ->where('entries.1.formattedAmount', '+$5.00')
            ->where('entries.1.description', 'Bought 500 credits')
            ->where('entries.1.generationId', null)
            ->where('entries.2.amountCents', 1_000)
            ->where('entries.0.createdAt', fn ($value) => is_string($value) && str_ends_with($value, '+00:00')),
        );
});

it('hands the buy dialog the amounts the server is configured to offer', function () {
    // `finance.purchase_presets` is the list the config describes as "the buttons the dialog shows",
    // and the band `PurchaseCreditsRequest` accepts is a deliberately separate number: the dialog
    // should offer the presets without having to know what counts as valid, and a hardcoded copy of
    // the list in a Vue file would outlive every change to the config by construction.
    $this->actingAs(creditUser(1_000))
        ->get(route('credits.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('credits/Index')
            ->where('purchasePresets', [500, 2_000, 5_000]),
        );
});

it('caps the ledger at the fifty rows a page can show', function () {
    $user = creditUser(0);

    foreach (range(1, 52) as $ignored) {
        app(TopUpCredits::class)($user, 100, 'purchase:' . Str::uuid());
    }

    $this->actingAs($user)
        ->get(route('credits.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('entries', 50)
            ->where('balance.balanceCents', 5_200),
        );
});

it('buys the credits the user asked for and leaves them spendable', function () {
    $user = creditUser(1_000);

    $this->actingAs($user)
        ->post(route('credits.store'), ['amount_cents' => 2_000])
        ->assertRedirect(route('credits.index'))
        ->assertSessionHasNoErrors();

    $rows = $user->getCreditLedger()->entries(1);

    expect($user->refresh()->getCreditBalance()->available())->toBe(3_000)
        ->and($rows[0]->type)->toBe(CreditTransactionType::TopUp)
        ->and($rows[0]->amountCents)->toBe(2_000);
});

it('takes either end of the band it advertises and nothing outside it', function () {
    $user = creditUser(0);

    $this->actingAs($user)->post(route('credits.store'), ['amount_cents' => 100])->assertSessionHasNoErrors();
    $this->actingAs($user)->post(route('credits.store'), ['amount_cents' => 100_000])->assertSessionHasNoErrors();

    expect($user->refresh()->getCreditBalance()->available())->toBe(100_100);

    $this->actingAs($user)
        ->post(route('credits.store'), ['amount_cents' => 50])
        ->assertSessionHasErrors('amount_cents');

    $this->actingAs($user)
        ->post(route('credits.store'), ['amount_cents' => 100_001])
        ->assertSessionHasErrors('amount_cents');

    expect($user->refresh()->getCreditBalance()->available())->toBe(100_100);
});

it('refuses an amount that is not a whole number of cents, or is missing', function () {
    $user = creditUser(0);

    $this->actingAs($user)
        ->post(route('credits.store'), ['amount_cents' => 'one hundred'])
        ->assertSessionHasErrors('amount_cents');

    $this->actingAs($user)
        ->post(route('credits.store'), ['amount_cents' => 12.5])
        ->assertSessionHasErrors('amount_cents');

    $this->actingAs($user)
        ->post(route('credits.store'), [])
        ->assertSessionHasErrors('amount_cents');

    expect($user->refresh()->getCreditBalance()->available())->toBe(0)
        ->and($user->getCreditLedger()->entries())->toBe([]);
});

it('shares the balance with every page, so the header can show it without a request', function () {
    $user = creditUser(1_000);
    // Holds are keyed "{$generation-uuid}:hold" by SubmitGeneration; the page only
    // reads the parked total, so a uuid stands in for the generation here.
    app(HoldCredits::class)(user: $user, amountCents: 16, idempotencyKey: Str::uuid() . ':hold');

    // The public landing page is the second half of the point: the prop is shared,
    // not bolted to the authenticated routes.
    foreach ([route('dashboard'), route('home')] as $url) {
        $this->actingAs($user)
            ->get($url)
            ->assertInertia(fn (Assert $page) => $page
                ->where('credits.balanceCents', 984)
                ->where('credits.formatted', '$9.84')
                ->where('credits.reservedCents', 16)
                ->where('credits.low', false),
            );
    }
});

it('shares no balance at all with a guest, so the header shows a link instead of zero dollars', function () {
    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page->where('credits', null));
});
