<?php

use App\Scopes\Confirmed;
use Bavix\Wallet\Models\Wallet;
use PromptEdit\Finance\DataTransferObjects\CreditLedgerEntry;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Finance\Support\Wallet\CreditTransactionMeta;

/**
 * A transaction the package left unconfirmed is a movement that has not happened
 * yet, so it must not reach the numbers a user is shown. The rule lives in one
 * invokable scope instead of being repeated on every ledger read.
 */
it('the scope drops unconfirmed rows but leaves them stored', function () {
    $user = creditUser();
    $ledger = $user->getCreditLedger();
    $wallet = $user->fresh()->getWallet('credits');

    $this->assertInstanceOf(Wallet::class, $wallet);

    $wallet->withdraw(
        400,
        CreditTransactionMeta::build(CreditTransactionType::Hold, 'gen-1:hold'),
        false,
    );

    $this->assertSame(2, $ledger->query()->count());
    $this->assertSame(1, $ledger->query()->tap(new Confirmed)->count());
});

it('an unconfirmed hold never shows up as reserved credit', function () {
    $user = creditUser();
    $ledger = $user->getCreditLedger();
    $wallet = $user->fresh()->getWallet('credits');

    $this->assertInstanceOf(Wallet::class, $wallet);

    $wallet->withdraw(
        400,
        CreditTransactionMeta::build(CreditTransactionType::Hold, 'gen-1:hold', generationId: 7),
        false,
    );

    $entries = $ledger->entries();

    $this->assertSame(
        ['top_up'],
        array_map(static fn (CreditLedgerEntry $entry): ?string => $entry->type?->value, $entries),
        'An unconfirmed movement has not happened yet, so it belongs on no page.',
    );
    $this->assertSame(0, $ledger->reservedCents());
});
