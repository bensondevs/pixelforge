<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Actions\Wallet;

use App\Models\Transaction;
use App\Models\User;
use Bavix\Wallet\Enums\TransactionType;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Finance\Support\Wallet\CreditBalanceWallet;
use PromptEdit\Finance\Support\Wallet\CreditTransactionMeta;
use PromptEdit\Finance\Support\Wallet\WalletTransactionIdempotency;

/**
 * Gives a previously held amount back.
 *
 * Runs on every terminal path: a failed generation is released with nothing
 * captured, and a succeeded one is released in full before the actual cost is
 * captured, which keeps the ledger readable ('hold 47, release 47, charge 39')
 * instead of a single opaque delta.
 */
final class ReleaseHold
{
    public function __construct(
        private readonly CreditBalanceWallet $creditBalanceWallet,
        private readonly WalletTransactionIdempotency $idempotency,
    ) {}

    /**
     * @param  array<string, mixed>  $extraMeta
     */
    public function __invoke(
        User $user,
        int $amountCents,
        string $idempotencyKey,
        ?int $generationId = null,
        array $extraMeta = [],
    ): ?Transaction {
        if ($amountCents < 1) {
            return null;
        }

        $wallet = $this->creditBalanceWallet->wallet($user);

        return $this->idempotency->once($wallet, $idempotencyKey, TransactionType::Deposit, fn (): Transaction => Transaction::resolve($wallet->deposit(
            $amountCents,
            CreditTransactionMeta::build(
                type: CreditTransactionType::HoldRelease,
                idempotencyKey: $idempotencyKey,
                generationId: $generationId,
                extra: $extraMeta,
            ),
        )));
    }
}
