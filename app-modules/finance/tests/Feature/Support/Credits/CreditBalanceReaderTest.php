<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature\Support\Credits;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PromptEdit\Finance\Actions\Wallet\CaptureCredits;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Actions\Wallet\ReleaseHold;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Finance\Support\Credits\UserCreditBalance;
use PromptEdit\Finance\Tests\Support\CreditFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The reader is asked of the user, not handed the user.
 *
 * A reader that took the user as an argument made every call site repeat who it was
 * about and let two different users slip into one expression by accident.
 * `$user->getCreditBalance()->available()` says the same thing once and makes the
 * mixing-up impossible, which is what the submit form, the header badge and the
 * credits page all need from the same numbers.
 */
it('the user hands back a reader bound to themselves', function () {
    $this->assertInstanceOf(UserCreditBalance::class, CreditFixture::fundedUser()->getCreditBalance());
});

it('a hold splits the balance into spendable and reserved', function () {
    $user = CreditFixture::fundedUser(1_000);

    app(HoldCredits::class)($user, 400, 'gen-1:hold');

    $this->assertSame(600, $user->getCreditBalance()->available());
    $this->assertSame(400, $user->getCreditBalance()->reserved());

    app(ReleaseHold::class)($user, 400, 'gen-1:release');

    $this->assertSame(0, $user->getCreditBalance()->reserved());
    $this->assertSame(1_000, $user->getCreditBalance()->available());
});

it('the balance and the ledger agree on what is reserved', function () {
    $user = CreditFixture::fundedUser(1_000);

    app(HoldCredits::class)($user, 400, 'gen-1:hold');

    $this->assertSame(
        $user->getCreditBalance()->reserved(),
        $user->getCreditLedger()->reservedCents(),
        'The balance reader asks the ledger, so the header badge and the credits page cannot disagree.',
    );
    $this->assertSame(400, $user->getCreditLedger()->reservedCents());
});

it('the reader formats for the ui and flags a low balance', function () {
    $user = CreditFixture::fundedUser(1_000);
    app(HoldCredits::class)($user, 970, 'gen-1:hold');

    $this->assertSame('$0.30', $user->getCreditBalance()->formatted());
    $this->assertTrue($user->getCreditBalance()->isLow());
    $this->assertFalse(CreditFixture::fundedUser(5_000)->getCreditBalance()->isLow());
});

it('an over captured account reads as a negative amount', function () {
    $user = CreditFixture::fundedUser(50);

    app(HoldCredits::class)($user, 47, 'gen-1:hold');
    app(ReleaseHold::class)($user, 47, 'gen-1:release');
    app(CaptureCredits::class)($user, 61, 'gen-1:capture');

    $this->assertSame(-11, $user->getCreditBalance()->available());
    $this->assertSame('-$0.11', $user->getCreditBalance()->formatted());
});

it('asserting affordability is the check the submit form needs', function () {
    $user = CreditFixture::fundedUser(100);

    $user->getCreditBalance()->assertCanAfford(100);

    $this->expectException(InsufficientCredits::class);
    $user->getCreditBalance()->assertCanAfford(101);
});

it('the shared props keep the keys the inertia page reads', function () {
    $user = CreditFixture::fundedUser(1_000);
    app(HoldCredits::class)($user, 400, 'gen-1:hold');

    $this->assertSame([
        'balanceCents' => 600,
        'formatted' => '$6.00',
        'low' => false,
        'reservedCents' => 400,
    ], $user->getCreditBalance()->toSharedArray());
});
