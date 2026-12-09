<?php

declare(strict_types=1);

namespace PromptEdit\Finance\DataTransferObjects;

use PromptEdit\Finance\Support\Money\CreditFormatter;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Finance\Support\Pricing\PriceEstimator;

/**
 * What a generation that has not been submitted yet would cost.
 *
 * Two numbers matter and they answer different questions:
 * `providerCostNanodollars` is the worst case Pixelforge could bill us - the
 * highest text and reasoning token counts the provider's own variance rules allow
 * - and `chargedCents` is what we hold against the user's balance to cover it. The
 * min values are the same arithmetic on the lower bounds and exist so the UI can
 * say "about $0.36, at most $0.47" instead of pretending to know.
 *
 * @see PriceEstimator
 */
final readonly class PriceEstimate
{
    /**
     * @param  array<string, array{tokens: int, nanodollars: int}>  $breakdown  per billed token type, at the worst case
     * @param  int  $maxChargedCents  the worst-case charge; the hold is that amount, so the two agree
     */
    public function __construct(
        public int $providerCostNanodollars,
        public int $minProviderCostNanodollars,
        public int $chargedCents,
        public int $minChargedCents,
        public array $breakdown,
        public int $maxChargedCents,
    ) {}

    /**
     * The provider cost the hold is based on: the upper bound, never the midpoint.
     */
    public function providerCost(): NanoMoney
    {
        return NanoMoney::of($this->providerCostNanodollars);
    }

    public function minProviderCost(): NanoMoney
    {
        return NanoMoney::of($this->minProviderCostNanodollars);
    }

    /**
     * @return array<string, int>
     */
    public function tokens(): array
    {
        return array_map(fn (array $line) => $line['tokens'], $this->breakdown);
    }

    /**
     * The estimate as the generate page and the estimate endpoint consume it.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $breakdown = array_map(fn (array $line) => [
            'tokens' => $line['tokens'],
            'nanodollars' => $line['nanodollars'],
            'usd' => NanoMoney::of($line['nanodollars'])->toUsdString(9),
        ], $this->breakdown);

        return [
            'providerCostNanodollars' => $this->providerCostNanodollars,
            'minProviderCostNanodollars' => $this->minProviderCostNanodollars,
            'providerCostUsd' => $this->providerCost()->toUsdString(9),
            'chargedCents' => $this->chargedCents,
            'minChargedCents' => $this->minChargedCents,
            'maxChargedCents' => $this->maxChargedCents,
            'charged' => CreditFormatter::usd($this->chargedCents),
            'minCharged' => CreditFormatter::usd($this->minChargedCents),
            'breakdown' => $breakdown,
        ];
    }
}
