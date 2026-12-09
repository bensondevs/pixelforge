<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature;

use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Actions\Wallet\ProvisionCreditWallet;

uses(CreditIntegrityTestCase::class);

/**
 * The balance stored on a wallet is a cache of the ledger; the ledger is the truth.
 * Out-of-sync wallets are exactly the failure a billing system must be able to
 * answer on demand, so the check is a command an interviewer can run rather than a
 * claim in a README.
 *
 * Deliberately NOT RefreshDatabase: see CreditIntegrityTestCase. Truncating between
 * tests lets the package run the way it does under real traffic.
 */
it('a consistent ledger reports no drift', function () {
    $user = $this->fundedUser();
    app(HoldCredits::class)($user, 400, 'gen-1:hold');

    $this->artisan('finance:verify-integrity')
        ->expectsOutputToContain('no drift')
        ->assertSuccessful();
});

it('reports a wallet whose balance does not match the ledger', function () {
    $user = $this->fundedUser();
    $this->tamperStoredBalance($user, 999_999);

    $this->artisan('finance:verify-integrity')
        ->expectsOutputToContain('drift detected')
        ->assertFailed();
});

it('fix rewrites the balance from the ledger', function () {
    $user = $this->fundedUser();
    app(HoldCredits::class)($user, 400, 'gen-1:hold');
    $this->tamperStoredBalance($user, 999_999);

    $this->assertSame(999_999, $this->storedBalance($user));

    $this->artisan('finance:verify-integrity --fix')->assertSuccessful();

    $this->assertSame(600, $this->storedBalance($user));
    $this->assertSame(600, $user->getCreditBalance()->available());

    $this->artisan('finance:verify-integrity')
        ->expectsOutputToContain('no drift')
        ->assertSuccessful();
});

it('a wallet without transactions sits at zero', function () {
    $user = $this->user();
    app(ProvisionCreditWallet::class)($user);
    $this->tamperStoredBalance($user, 5);

    $this->artisan('finance:verify-integrity --fix')->assertSuccessful();

    $this->assertSame(0, $user->getCreditBalance()->available());
    $this->assertSame(0, $this->storedBalance($user));
});
