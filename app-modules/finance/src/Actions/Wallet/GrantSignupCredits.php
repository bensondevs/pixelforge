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
 * Opens a brand new account with the credit `finance.signup_credits` promises.
 *
 * The config has always described that figure as what a new account is granted "so the demo flow is
 * usable before a (fake) purchase happens", and an account that starts at zero cannot generate anything
 * until it has found the credits page. This is the code that finally spends it.
 *
 * It is its own action rather than a call to `TopUpCredits` because the ledger's vocabulary is the point:
 * a welcome grant is not a purchase, and the credits page has to be able to tell them apart without
 * reading a description. Same shape as `TopUpCredits` for the same reason - every write that moves money
 * carries an idempotency key, and the key here is built from the user's own id, so registration, the
 * seeder and a re-run of either all describe one deposit and only the first of them is recorded. That is
 * also why this is an action a caller invokes instead of a model event on `User`: `ProvisionCreditWallet`
 * explains why a signup hook cannot be trusted to catch every door a user arrives through, and a
 * repeatable call does not need to.
 */
final readonly class GrantSignupCredits
{
    public function __construct(
        private CreditBalanceWallet $creditBalanceWallet,
        private WalletTransactionIdempotency $idempotency,
    ) {}

    public function __invoke(User $user): ?Transaction
    {
        $amountCents = (int) config('finance.signup_credits', 0);

        if ($amountCents < 1) {
            return null;
        }

        $wallet = $this->creditBalanceWallet->wallet($user);
        $idempotencyKey = 'signup:' . $user->getKey();

        return $this->idempotency->once($wallet, $idempotencyKey, TransactionType::Deposit, fn (): Transaction => Transaction::resolve($wallet->deposit(
            $amountCents,
            CreditTransactionMeta::build(
                type: CreditTransactionType::Signup,
                idempotencyKey: $idempotencyKey,
                description: __('Starter credits for a new account'),
            ),
        )));
    }
}
