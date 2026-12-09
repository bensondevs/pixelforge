<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support;

use App\Models\User;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Finance\Support\Wallet\CreditBalanceWallet;
use PromptEdit\Finance\Support\Wallet\CreditLedger;

/**
 * The read side of a user's credits: what is spendable, what is held, how it is
 * worded in the UI.
 *
 * `available` is the wallet balance itself - a hold is already a withdrawal, so
 * nothing is subtracted here and the number can never be double counted.
 */
final class CreditBalance
{
    public function __construct(
        private readonly CreditBalanceWallet $creditBalanceWallet,
        private readonly CreditLedger $creditLedger,
    ) {}

    public function available(User $user): int
    {
        return $this->creditBalanceWallet->balanceCents($user);
    }

    /**
     * Cents parked in holds that are still running.
     */
    public function reserved(User $user): int
    {
        return $this->creditLedger->reservedCents($user);
    }

    public function formatted(User $user): string
    {
        return CreditFormatter::usd($this->available($user));
    }

    /**
     * True when the balance would not cover a couple more generations - the cue
     * for the header badge and the "top up" nudge on the generate page.
     */
    public function isLow(User $user): bool
    {
        return $this->available($user) < (int) config('finance.low_balance_cents', 200);
    }

    /**
     * @throws InsufficientCredits
     */
    public function assertCanAfford(User $user, int $cents): void
    {
        $available = $this->available($user);

        if ($available < $cents) {
            throw new InsufficientCredits($cents, $available);
        }
    }

    /**
     * Props for the persistent Inertia share, so every page can render the
     * balance without re-querying the ledger.
     *
     * @return array{balanceCents: int, formatted: string, low: bool, reservedCents: int}
     */
    public function toSharedArray(User $user): array
    {
        return [
            'balanceCents' => $this->available($user),
            'formatted' => $this->formatted($user),
            'low' => $this->isLow($user),
            'reservedCents' => $this->reserved($user),
        ];
    }
}
