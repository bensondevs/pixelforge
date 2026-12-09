<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Pricing;

use InvalidArgumentException;
use PromptEdit\Finance\Support\Money\NanoMoney;

/**
 * Turns the provider's token usage into an exact money amount.
 *
 * Pixelforge bills each of the four token kinds at its own dollars-per-1M rate
 * and never rounds, so the whole calculation stays in bcmath and only ever
 * leaves nanodollars: cost = tokens x rate x 1,000 nanodollars.
 */
final class TokenPricer
{
    /**
     * The token types the provider bills, in the order its payloads list them.
     */
    public const array TOKEN_TYPES = [
        'input_text_tokens',
        'input_image_tokens',
        'output_tokens',
        'reasoning_tokens',
    ];

    /**
     * Nanodollars for $tokens billed at $rateUsdPer1m dollars per million tokens.
     */
    public static function costNanodollars(int $tokens, string | int | float $rateUsdPer1m): int
    {
        if ($tokens === 0) {
            return 0;
        }

        $rate = self::rateString($rateUsdPer1m);

        // cost_usd = tokens x rate / 1,000,000 and one USD is 1e9 nanodollars,
        // so nanodollars = tokens x rate x 1,000. bcmath keeps that exact for
        // every rate the provider publishes, then truncates below a nanodollar.
        $nanodollars = bcmul(bcmul((string) $tokens, $rate, 9), '1000', 9);

        return (int) bcdiv($nanodollars, '1', 0);
    }

    /**
     * Per-token-type nanodollars, keyed exactly like the provider's usage object.
     *
     * @param  array<string, mixed>  $usage
     * @param  array<string, string|int|float>  $rates
     * @return array<string, int>
     */
    public static function breakdown(array $usage, array $rates): array
    {
        $breakdown = [];

        foreach (self::TOKEN_TYPES as $type) {
            $tokens = self::tokens($usage[$type] ?? null);
            $rate = $rates[$type] ?? null;

            if ($tokens === 0 || blank($rate)) {
                $breakdown[$type] = 0;

                continue;
            }

            $breakdown[$type] = self::costNanodollars($tokens, $rate);
        }

        return $breakdown;
    }

    /**
     * @param  array<string, mixed>  $usage
     * @param  array<string, string|int|float>  $rates
     */
    public static function totalNanodollars(array $usage, array $rates): int
    {
        return array_sum(self::breakdown($usage, $rates));
    }

    /**
     * @param  array<string, mixed>  $usage
     * @param  array<string, string|int|float>  $rates
     */
    public static function cost(array $usage, array $rates): NanoMoney
    {
        return NanoMoney::of(self::totalNanodollars($usage, $rates));
    }

    private static function tokens(mixed $value): int
    {
        if (blank($value) || ! is_numeric($value)) {
            return 0;
        }

        return (int) $value;
    }

    /**
     * Normalises a rate into an exact decimal string so no float ever enters the
     * multiplication.
     *
     * @return numeric-string
     */
    private static function rateString(string | int | float $rate): string
    {
        $value = match (true) {
            is_int($rate) => (string) $rate,
            is_float($rate) => rtrim(rtrim(sprintf('%.9f', $rate), '0'), '.'),
            default => trim($rate),
        };

        if (blank($value) || ! is_numeric($value)) {
            throw new InvalidArgumentException("Rate [$rate] is not a numeric USD amount.");
        }

        return $value;
    }
}
