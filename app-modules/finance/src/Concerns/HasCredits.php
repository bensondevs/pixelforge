<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Concerns;

use PromptEdit\Finance\Support\Credits\UserCreditBalance;
use PromptEdit\Finance\Support\Credits\UserCreditLedger;

/**
 * Lets a user answer questions about their own credits.
 *
 * Both readers live in the finance module, which owns the wallet vocabulary; all
 * this trait does is bind them to $this so a controller, a job or a resource writes
 * $user->getCreditBalance()->available() or $user->getCreditLedger()->entries()
 * instead of importing support classes and passing the same user twice.
 *
 * @require \App\Models\User
 */
trait HasCredits
{
    public function getCreditBalance(): UserCreditBalance
    {
        return UserCreditBalance::for($this);
    }

    public function getCreditLedger(): UserCreditLedger
    {
        return UserCreditLedger::for($this);
    }
}
