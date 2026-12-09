<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Actions\Wallet;

use App\Models\User;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Database\UniqueConstraintViolationException;
use PromptEdit\Finance\Enums\CreditWalletSlug;

/**
 * Every user has exactly one credit wallet, created lazily.
 *
 * Lazy beats a signup hook here: the starter kit registers users through several
 * paths (Fortify, seeder, tests, admin import), and a missing wallet would
 * otherwise mean a missing balance for whoever came through the door we forgot.
 * The unique (holder, slug) index makes a concurrent create lose gracefully.
 */
final readonly class ProvisionCreditWallet
{
    public function __invoke(User $user): Wallet
    {
        $slug = CreditWalletSlug::Credits->value;

        $existing = $user->getWallet($slug);

        if ($existing instanceof Wallet) {
            return $existing;
        }

        try {
            return $user->createWallet([
                'name' => 'Credits',
                'slug' => $slug,
                // decimal_places stays at the package default of 2: a credit is a
                // cent, so the wallet works in whole minor units.
                'meta' => [
                    'currency' => 'USD',
                    'unit' => 'cents',
                ],
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another process won the race; theirs is the row that counts.
            $user->unsetRelation('wallets');

            return $user->getWalletOrFail($slug);
        }
    }
}
