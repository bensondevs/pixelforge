<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Money;

/**
 * The one place cents become text.
 *
 * Credits are whole cents everywhere in the system, so every rendering goes
 * through here: no float division, and the sign always comes from the integer.
 */
final class CreditFormatter
{
    /**
     * Minor units to plain text with no currency sign: 123_456 => "1,234.56".
     */
    public static function amount(?int $cents): string
    {
        $cents ??= 0;

        $sign = $cents < 0 ? '-' : '';

        $absolute = abs($cents);

        return str($sign)
            ->append(number_format(intdiv($absolute, 100)))
            ->append('.')
            ->append(str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT))
            ->toString();
    }

    /**
     * 123_456 => "$1,234.56", -11 => "-$0.11".
     */
    public static function usd(int $cents): string
    {
        return ($cents < 0 ? '-$' : '$') . self::amount(abs($cents));
    }

    /**
     * Ledger view: the direction is explicit, so "+$25.00" and "-$0.47" never
     * rely on colour alone.
     */
    public static function signed(int $cents): string
    {
        return ($cents < 0 ? '-' : '+') . self::usd(abs($cents));
    }
}
