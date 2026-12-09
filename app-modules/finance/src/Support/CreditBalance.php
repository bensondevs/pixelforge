<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support;

use App\Models\User;

/**
 * The entry point to the read side of credits.
 *
 * It holds no numbers of its own - a balance is always somebody's - so its single
 * job is to hand back the user-bound reader. The wallet lookups behind it stay
 * cached for the rest of the request because CreditBalanceWallet is scoped.
 *
 * @see UserCreditBalance
 */
final readonly class CreditBalance
{
    public function for(User $user): UserCreditBalance
    {
        return UserCreditBalance::for($user);
    }
}
