<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Wallet;

use App\Models\User;
use Bavix\Wallet\Models\Wallet;
use PromptEdit\Finance\Actions\Wallet\ProvisionCreditWallet;
use PromptEdit\Finance\Enums\CreditWalletSlug;

/**
 * Resolves the one wallet a user's credits live in.
 *
 * Every read refreshes the holder first: bavix caches wallets on the model
 * instance, and a queue worker that charges the same user twice in one job must
 * not act on a balance from before the first charge.
 */
final readonly class CreditBalanceWallet
{
    public function __construct(
        private ProvisionCreditWallet $provisionCreditWallet,
    ) {}

    public static function slug(): string
    {
        return CreditWalletSlug::Credits->getKey();
    }

    public function wallet(User $user): Wallet
    {
        $user->refresh();

        return ($this->provisionCreditWallet)(user: $user);
    }

    /**
     * The stored balance in whole cents, negative when a capture overran a hold.
     */
    public function balanceCents(User $user): int
    {
        return $this->wallet($user)->balanceInt;
    }
}
