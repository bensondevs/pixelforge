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
 * A manual, signed correction: goodwill credit, a clawback, a support fix.
 *
 * The sign of the amount decides the direction, and a clawback is allowed to
 * take the balance below zero for the same reason a capture is - the operator is
 * correcting history, not asking permission.
 */
final readonly class AdjustCredits
{
    public function __construct(
        private CreditBalanceWallet $creditBalanceWallet,
        private WalletTransactionIdempotency $idempotency,
    ) {}

    /**
     * @param  array<string, mixed>  $extraMeta
     */
    public function __invoke(
        User $user,
        int $amountCents,
        string $idempotencyKey,
        ?string $description = null,
        array $extraMeta = [],
    ): ?Transaction {
        if ($amountCents === 0) {
            return null;
        }

        $wallet = $this->creditBalanceWallet->wallet($user);

        $meta = CreditTransactionMeta::build(
            type: CreditTransactionType::Adjustment,
            idempotencyKey: $idempotencyKey,
            description: $description,
            extra: $extraMeta,
        );

        if ($amountCents > 0) {
            return $this->idempotency->once(
                $wallet,
                $idempotencyKey,
                TransactionType::Deposit,
                fn (): Transaction => Transaction::resolve($wallet->deposit($amountCents, $meta)),
            );
        }

        return $this->idempotency->once(
            $wallet,
            $idempotencyKey,
            TransactionType::Withdraw,
            fn (): Transaction => Transaction::resolve($wallet->forceWithdraw(abs($amountCents), $meta)),
        );
    }
}
