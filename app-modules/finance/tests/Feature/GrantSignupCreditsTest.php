<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PromptEdit\Finance\Actions\Wallet\GrantSignupCredits;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\Tests\Support\CreditFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Puts the account in the state the finance config has always promised: `signup_credits` is documented as
 * "granted to a brand new account so the demo flow is usable before a (fake) purchase happens", which is
 * only true once something actually grants it.
 *
 * Two things the ledger has to keep doing. The row is typed `signup` rather than `top_up`, because the
 * credits page explains a movement from its type and a welcome grant is not a purchase. And the write is
 * keyed to the user's own id, so registration, the seeder and a re-run of either all describe the same
 * single deposit - which is what lets two entry points exist without either of them needing to know the
 * other ran.
 */
it('grants a new account the configured credit', function () {
    $user = User::factory()->create();

    app(GrantSignupCredits::class)($user);

    $this->assertSame(1_000, CreditFixture::availableCents($user));
    $this->assertSame([['signup', 1_000]], CreditFixture::ledger($user));
});

it('says what the money was for on the row the credits page reads', function () {
    $user = User::factory()->create();

    app(GrantSignupCredits::class)($user);

    $entry = $user->getCreditLedger()->entries()[0];

    $this->assertSame('Welcome credit', $entry->label);
    $this->assertSame('+$10.00', $entry->formattedAmount);
});

it('grants once however many paths ask for it', function () {
    $user = User::factory()->create();

    $grant = app(GrantSignupCredits::class);
    $grant($user);
    $grant($user->fresh());
    $grant($user->fresh());

    $this->assertSame(1_000, CreditFixture::availableCents($user));
    $this->assertSame(1, Transaction::query()->whereBelongsTo($user->getWalletOrFail('credits'))->count());
});

it('grants nothing when the configuration grants nothing', function () {
    config(['finance.signup_credits' => 0]);

    $user = User::factory()->create();

    app(GrantSignupCredits::class)($user);

    $this->assertSame(0, Transaction::query()->count());
    $this->assertSame(0, CreditFixture::availableCents($user));
});

it('leaves a user who already bought credits alone', function () {
    $user = User::factory()->create();

    $grant = app(GrantSignupCredits::class);
    $grant($user);

    app(TopUpCredits::class)($user, 2_500, "purchase:{$user->id}");
    $grant($user->fresh());

    $this->assertSame(3_500, CreditFixture::availableCents($user));
    $this->assertSame([['signup', 1_000], ['top_up', 2_500]], CreditFixture::ledger($user));
});
