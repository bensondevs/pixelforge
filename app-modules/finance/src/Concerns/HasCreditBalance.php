<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Concerns;

use PromptEdit\Finance\Support\CreditBalance;
use PromptEdit\Finance\Support\UserCreditBalance;
use PromptEdit\Finance\Support\UserCreditLedger;

/**
 * Lets a user answer questions about their own credits.
 *
 * The reader lives in the finance module, which owns the wallet vocabulary; all
 * this trait does is bind it to $this so a controller, a job or a resource writes
 * $user->getCreditBalance()->available() instead of importing two support classes
 * and passing the same user twice.
 */
trait HasCreditBalance
{
    public function getCreditBalance(): UserCreditBalance
    {
        return app(CreditBalance::class)->for($this);
    }

    public function getCreditLedger(): UserCreditLedger
    {
        return UserCreditLedger::for($this);
    }
}
