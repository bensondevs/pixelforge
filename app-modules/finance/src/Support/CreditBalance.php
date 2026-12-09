<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support;

use App\Models\User;
use PromptEdit\Finance\Support\Wallet\CreditBalanceWallet;
use PromptEdit\Finance\Support\Wallet\CreditLedger;

/**
 * The entry point to the read side of credits.
 *
 * It holds no numbers of its own - a balance is always somebody's - so its single
 * job is to bind the ledger services to one user and hand back that reader. It
 * stays a scoped container service because the wallet lookups behind it are worth
 * caching for the rest of the request.
 *
 * @see UserCreditBalance
 */
final readonly class CreditBalance
{
    public function __construct(
        private CreditBalanceWallet $creditBalanceWallet,
        private CreditLedger $creditLedger,
    ) {}

    public function for(User $user): UserCreditBalance
    {
        return new UserCreditBalance(
            user: $user,
            creditBalanceWallet: $this->creditBalanceWallet,
            creditLedger: $this->creditLedger,
        );
    }
}
