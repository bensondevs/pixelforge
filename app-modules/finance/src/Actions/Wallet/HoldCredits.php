<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Actions\Wallet;

use App\Models\Transaction;
use App\Models\User;
use Bavix\Wallet\Enums\TransactionType;
use Bavix\Wallet\Exceptions\BalanceIsEmpty;
use Bavix\Wallet\Exceptions\InsufficientFunds;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Finance\Support\Wallet\CreditBalanceWallet;
use PromptEdit\Finance\Support\Wallet\CreditTransactionMeta;
use PromptEdit\Finance\Support\Wallet\WalletTransactionIdempotency;

/**
 * Reserves the worst-case cost of a generation the moment it is submitted.
 *
 * Pixelforge only tells us the real token counts when the job finishes, so the
 * alternative to a hold is either overcharging on a guess or letting people
 * generate on credit they do not have. The hold is an ordinary withdrawal that
 * a later ReleaseHold gives back.
 */
final class HoldCredits
{
    public function __construct(
        private readonly CreditBalanceWallet $creditBalanceWallet,
        private readonly WalletTransactionIdempotency $idempotency,
    ) {}

    /**
     * @param  array<string, mixed>  $extraMeta
     *
     * @throws InsufficientCredits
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

        return $this->idempotency->once($wallet, $idempotencyKey, TransactionType::Withdraw, function () use (
            $wallet,
            $amountCents,
            $idempotencyKey,
            $generationId,
            $extraMeta,
            $user,
        ): Transaction {
            if (! $wallet->canWithdraw($amountCents)) {
                throw new InsufficientCredits($amountCents, $wallet->balanceInt);
            }

            try {
                return Transaction::resolve($wallet->withdraw($amountCents, CreditTransactionMeta::build(
                    type: CreditTransactionType::Hold,
                    idempotencyKey: $idempotencyKey,
                    generationId: $generationId,
                    extra: $extraMeta,
                )));
            } catch (BalanceIsEmpty|InsufficientFunds $exception) {
                // Another request spent the balance between the check and the
                // write; the package refused it, so report it as our own error.
                throw new InsufficientCredits(
                    $amountCents,
                    $this->creditBalanceWallet->balanceCents($user),
                    $exception,
                );
            }
        });
    }
}
