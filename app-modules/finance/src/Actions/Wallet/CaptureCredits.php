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
 * Books the real cost of a generation that finished.
 *
 * This deliberately uses forceWithdraw: the actual amount can exceed the
 * worst-case hold when the model reasoned longer than the estimate allowed, and
 * silently rounding the charge down would be a pricing lie. The account is
 * allowed to go negative and the admin report surfaces it instead.
 */
final readonly class CaptureCredits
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
        ?int $generationId = null,
        array $extraMeta = [],
    ): ?Transaction {
        if ($amountCents < 1) {
            return null;
        }

        $wallet = $this->creditBalanceWallet->wallet($user);

        return $this->idempotency->once(
            $wallet,
            $idempotencyKey,
            TransactionType::Withdraw,
            fn (): Transaction => Transaction::resolve($wallet->forceWithdraw(
                amount: $amountCents,
                meta: CreditTransactionMeta::build(
                    type: CreditTransactionType::Capture,
                    idempotencyKey: $idempotencyKey,
                    generationId: $generationId,
                    extra: $extraMeta,
                ),
            )),
        );
    }
}
