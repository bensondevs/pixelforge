<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Credits;

use App\Models\User;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Finance\Support\Money\CreditFormatter;
use PromptEdit\Finance\Support\Wallet\CreditBalanceWallet;

/**
 * One user's credits, read.
 *
 * Spendable and reserved are two different numbers and the UI needs both:
 * `available` is the wallet balance itself - a hold is already a withdrawal, so
 * nothing is subtracted here and the amount can never be double counted - while
 * `reserved` is the cents parked in holds whose generations are still running.
 *
 * The user is fixed for the lifetime of this object, which is the point: no call
 * site can ask about one account and render another.
 */
final readonly class UserCreditBalance
{
    public function __construct(
        private User $user,
        private CreditBalanceWallet $creditBalanceWallet,
        private UserCreditLedger $creditLedger,
    ) {}

    public static function for(User $user): self
    {
        return new self(
            user: $user,
            creditBalanceWallet: app(CreditBalanceWallet::class),
            creditLedger: UserCreditLedger::for($user),
        );
    }

    /**
     * Cents the user may spend right now.
     */
    public function available(): int
    {
        return $this->creditBalanceWallet->balanceCents($this->user);
    }

    /**
     * Cents parked in holds that are still running.
     */
    public function reserved(): int
    {
        return $this->creditLedger->reservedCents();
    }

    public function formatted(): string
    {
        return CreditFormatter::usd($this->available());
    }

    /**
     * True when the balance would not cover a couple more generations - the cue
     * for the header badge and the "top up" nudge on the generate page.
     */
    public function isLow(): bool
    {
        return $this->available() < $this->lowThreshold();
    }

    /**
     * The submit form's guard, so a generation never starts on credit that is not
     * there and the caller does not have to compare numbers itself.
     *
     * @throws InsufficientCredits
     */
    public function assertCanAfford(int $cents): void
    {
        $available = $this->available();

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
    public function toSharedArray(): array
    {
        $available = $this->available();

        return [
            'balanceCents' => $available,
            'formatted' => CreditFormatter::usd($available),
            'low' => $available < $this->lowThreshold(),
            'reservedCents' => $this->reserved(),
        ];
    }

    private function lowThreshold(): int
    {
        return (int) config('finance.low_balance_cents');
    }
}
