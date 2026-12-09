<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature;

use App\Models\Transaction;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PromptEdit\Finance\Actions\Wallet\AdjustCredits;
use PromptEdit\Finance\Actions\Wallet\CaptureCredits;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Actions\Wallet\ReleaseHold;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Finance\Tests\Support\CreditFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The billing rule the whole app hangs on: submit debits a worst-case hold,
 * succeeded releases it and captures the actual amount, failed releases it and
 * captures nothing. Every action is keyed by an idempotency key, so a replayed
 * webhook or a retried job can never charge anybody twice.
 *
 * Credits are a bavix/laravel-wallet balance measured in whole cents; the
 * business reason for a movement lives in the transaction meta.
 */
it('opens the credit wallet the first time credits are purchased', function () {
    $user = CreditFixture::fundedUser(0);

    $this->assertSame(0, Wallet::query()->where('slug', 'credits')->count());

    app(TopUpCredits::class)($user, 2_500, 'purchase:seed');

    $wallet = $user->fresh()->getWallet('credits');

    $this->assertInstanceOf(Wallet::class, $wallet);
    $this->assertSame(2_500, $wallet->balanceInt);
    $this->assertSame(2_500, CreditFixture::availableCents($user));
});

it('a hold moves cents out of the balance and records a debit', function () {
    $user = CreditFixture::fundedUser();

    app(HoldCredits::class)($user, 47, 'gen-1:hold');

    $this->assertSame(9_953, CreditFixture::availableCents($user));
    $this->assertSame([['top_up', 10_000], ['hold', -47]], CreditFixture::ledger($user));
});

it('refuses to hold more than the balance and charges nothing', function () {
    $user = CreditFixture::fundedUser(30);

    try {
        app(HoldCredits::class)($user, 47, 'gen-1:hold');
        $this->fail('Expected InsufficientCredits to be thrown.');
    } catch (InsufficientCredits $exception) {
        $this->assertSame(47, $exception->requiredCents);
        $this->assertSame(30, $exception->availableCents);
        $this->assertStringContainsString('$0.47', $exception->toValidationMessage());
    }

    $this->assertSame(30, CreditFixture::availableCents($user));
    $this->assertSame([['top_up', 30]], CreditFixture::ledger($user));
});

it('a replayed idempotency key is a no op', function () {
    $user = CreditFixture::fundedUser();
    $hold = app(HoldCredits::class);

    $first = $hold($user, 47, 'gen-1:hold');
    $second = $hold($user, 47, 'gen-1:hold');

    $this->assertNotNull($first);
    $this->assertNull($second);
    $this->assertSame(1, Transaction::query()->where('meta->idempotency_key', 'gen-1:hold')->count());
    $this->assertSame(9_953, CreditFixture::availableCents($user));
});

it('hold then release returns the balance to where it started', function () {
    $user = CreditFixture::fundedUser();

    app(HoldCredits::class)($user, 47, 'gen-1:hold');
    app(ReleaseHold::class)($user, 47, 'gen-1:release');

    $this->assertSame(10_000, CreditFixture::availableCents($user));
    $this->assertSame([['top_up', 10_000], ['hold', -47], ['hold_release', 47]], CreditFixture::ledger($user));
});

it('a replayed release never double refunds', function () {
    $user = CreditFixture::fundedUser();
    $release = app(ReleaseHold::class);

    app(HoldCredits::class)($user, 47, 'gen-1:hold');
    $release($user, 47, 'gen-1:release');
    $again = $release($user, 47, 'gen-1:release');

    $this->assertNull($again);
    $this->assertSame(10_000, CreditFixture::availableCents($user));
});

it('settling a succeeded generation nets out at the actual cost', function () {
    $user = CreditFixture::fundedUser();

    app(HoldCredits::class)($user, 47, 'gen-1:hold');      // worst case estimate
    app(ReleaseHold::class)($user, 47, 'gen-1:release');
    app(CaptureCredits::class)($user, 39, 'gen-1:capture'); // what it really cost

    $this->assertSame(9_961, CreditFixture::availableCents($user));
    $this->assertSame([
        ['top_up', 10_000],
        ['hold', -47],
        ['hold_release', 47],
        ['capture', -39],
    ], CreditFixture::ledger($user));
    $this->assertSame(
        39,
        $user->getCreditLedger()->capturedCents(),
        'The spend summary shows what the generations actually cost, not what was parked in holds.',
    );
});

it('capturing more than was held is allowed and shows as a negative balance', function () {
    $user = CreditFixture::fundedUser(50);

    app(HoldCredits::class)($user, 47, 'gen-1:hold');
    app(ReleaseHold::class)($user, 47, 'gen-1:release');
    app(CaptureCredits::class)($user, 61, 'gen-1:capture');

    $this->assertSame(-11, CreditFixture::availableCents($user));
    $this->assertSame('-$0.11', $user->getCreditBalance()->formatted());
});

it('a failed generation only releases the hold', function () {
    $user = CreditFixture::fundedUser();

    app(HoldCredits::class)($user, 47, 'gen-1:hold');
    app(ReleaseHold::class)($user, 47, 'gen-1:release');

    $this->assertSame(['top_up', 'hold', 'hold_release'], array_column(CreditFixture::ledger($user), 0), 'A generation that never succeeded must not be captured.');
    $this->assertSame(10_000, CreditFixture::availableCents($user));
});

it('zero amounts never touch the ledger', function () {
    $user = CreditFixture::fundedUser();

    $this->assertNull(app(HoldCredits::class)($user, 0, 'gen-1:hold'));
    $this->assertNull(app(ReleaseHold::class)($user, 0, 'gen-1:release'));
    $this->assertNull(app(CaptureCredits::class)($user, 0, 'gen-1:capture'));
    $this->assertNull(app(TopUpCredits::class)($user, 0, 'purchase:x'));

    $this->assertSame(1, Transaction::query()->count());
});

it('an admin adjustment can move the balance either way', function () {
    $user = CreditFixture::fundedUser(1_000);

    app(AdjustCredits::class)($user, -250, 'manual:goodwill', 'Goodwill refund reversal');
    app(AdjustCredits::class)($user, 500, 'manual:promo', 'Launch credit');

    $this->assertSame(1_250, CreditFixture::availableCents($user));
    $this->assertSame(['top_up', 'adjustment', 'adjustment'], array_column(CreditFixture::ledger($user), 0));
});

it('exposes the generation a charge belongs to', function () {
    $user = CreditFixture::fundedUser();

    $hold = app(HoldCredits::class)($user, 47, 'gen-1:hold', generationId: 12345);

    $this->assertInstanceOf(Transaction::class, $hold);

    $credit = $hold->credit();

    $this->assertSame(12345, $credit->generationId());
    $this->assertSame(CreditTransactionType::Hold, $credit->type());
    $this->assertSame(-47, $credit->amountCents());
    $this->assertSame(1, Transaction::query()->where('meta->generation_id', 12345)->count());
});

it('separates what is held from what is spendable', function () {
    $user = CreditFixture::fundedUser(1_000);
    $balance = $user->getCreditBalance();

    app(HoldCredits::class)($user, 400, 'gen-1:hold');

    $this->assertSame(600, $balance->available());
    $this->assertSame(400, $balance->reserved());

    app(ReleaseHold::class)($user, 400, 'gen-1:release');

    $this->assertSame(0, $balance->reserved());
    $this->assertSame(1_000, $balance->available());
});

it('the ledger entry reads the way the credits page needs it', function () {
    $user = CreditFixture::fundedUser(1_000);

    app(HoldCredits::class)($user, 47, 'gen-1:hold', generationId: 7);

    $entry = $user->getCreditLedger()->entries()[0];

    $this->assertSame('Hold', $entry->label);
    $this->assertSame('-$0.47', $entry->formattedAmount);
    $this->assertSame(7, $entry->generationId);
    $this->assertSame('hold', $entry->toArray()['type']);
});

it('the balance helper describes a low balance for the ui', function () {
    $user = CreditFixture::fundedUser(1_000);
    app(HoldCredits::class)($user, 970, 'gen-1:hold');

    $balance = $user->getCreditBalance();

    $this->assertSame(30, $balance->available());
    $this->assertSame('$0.30', $balance->formatted());
    $this->assertTrue($balance->isLow());
    $this->assertFalse(CreditFixture::fundedUser(5_000)->getCreditBalance()->isLow());
});

it('assert can afford is the check the submit form needs', function () {
    $user = CreditFixture::fundedUser(100);

    $user->getCreditBalance()->assertCanAfford(100);

    $this->expectException(InsufficientCredits::class);
    $user->getCreditBalance()->assertCanAfford(101);
});
