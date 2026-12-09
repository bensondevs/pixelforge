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
 * Adds credits, the way a purchase would.
 *
 * There is no payment provider in this brief, so the caller supplies the
 * idempotency key ("purchase:{uuid}") and a double-clicked buy button or a
 * replayed request still tops the account up exactly once.
 */
final class TopUpCredits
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
        ?string $description = null,
        array $extraMeta = [],
    ): ?Transaction {
        if ($amountCents < 1) {
            return null;
        }

        $wallet = $this->creditBalanceWallet->wallet($user);

        return $this->idempotency->once($wallet, $idempotencyKey, TransactionType::Deposit, fn (): Transaction => Transaction::resolve($wallet->deposit(
            $amountCents,
            CreditTransactionMeta::build(
                type: CreditTransactionType::TopUp,
                idempotencyKey: $idempotencyKey,
                description: $description,
                extra: $extraMeta,
            ),
        )));
    }
}
