<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;

/**
 * Why a ledger entry exists, stored in the wallet transaction's `meta.type`.
 *
 * bavix/laravel-wallet only knows whether money entered or left a wallet
 * (its own `type` column is deposit/withdraw); this enum is the business half of
 * the story, so the credits page can say "Hold release" instead of "Deposit".
 */
enum CreditTransactionType: string
{
    use EnumExtension;

    case Hold = 'hold';

    case HoldRelease = 'hold_release';

    case Capture = 'capture';

    case TopUp = 'top_up';

    /**
     * The starter credit a brand new account is opened with, before anybody has
     * bought anything - which is why it is not a `top_up`.
     */
    case Signup = 'signup';

    case Adjustment = 'adjustment';

    /**
     * Does this type always take credits away? An adjustment can go either way,
     * so its direction comes from the amount instead.
     */
    public function isDebit(): bool
    {
        return $this->isIn([self::Hold, self::Capture]);
    }

    /**
     * Only a hold is expected to be given back; a capture is the real charge.
     */
    public function isReversible(): bool
    {
        return $this->is(self::Hold);
    }

    /**
     * The signed minor-unit amount exactly as the ledger should store it.
     */
    public function signed(int $cents): int
    {
        if ($this->is(self::Adjustment)) {
            return $cents;
        }

        return $this->isDebit() ? -abs($cents) : abs($cents);
    }

    public function label(): string
    {
        return match ($this) {
            self::Hold => 'Hold',
            self::HoldRelease => 'Hold release',
            self::Capture => 'Charge',
            self::TopUp => 'Purchase',
            self::Signup => 'Welcome credit',
            self::Adjustment => 'Adjustment',
        };
    }
}
