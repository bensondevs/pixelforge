<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support;

use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\DataTransferObjects\PriceEstimate;

/**
 * Prices a generation that has not been submitted yet.
 *
 * Pixelforge's API deliberately never returns a price - it reports token usage
 * once the work is done - so the estimate is rebuilt from the provider's own
 * counting rules: prompt characters divided into text tokens (with the documented
 * variance band), 765 tokens per reference image, an exact output-token cell per
 * quality and size, and a reasoning range per quality. Only the text and reasoning
 * counts are unknown, and the hold has to survive the worst value of both.
 *
 * Settling is a different job: it uses the rates stored on the generation, because
 * rates can move between submit and complete. This class is only ever called
 * before a submission.
 */
final class PriceEstimator
{
    public function __construct(
        private readonly ProvidesPricingSnapshot $pricing,
        private readonly ?int $markupPercent = null,
    ) {}

    /**
     * @param  string  $prompt  the text that will be sent, counted in Unicode characters
     * @param  string  $size  one of the provider's pixel sizes, eg. 1536x1024
     * @param  string  $quality  low | medium | high
     * @param  int  $referenceImages  how many reference images the provider will bill
     * @param  PricingSnapshot|null  $snapshot  price against a specific table (eg. one captured for a retry) instead of the live one
     */
    public function estimate(
        string $prompt,
        string $size,
        string $quality,
        int $referenceImages = 0,
        ?PricingSnapshot $snapshot = null,
    ): PriceEstimate {
        $snapshot ??= $this->pricing->snapshot();

        $bounds = $snapshot->textTokenBounds(mb_strlen($prompt));
        $imageTokens = $snapshot->referenceImageTokens($referenceImages);
        $outputTokens = $snapshot->outputTokens($quality, $size);
        $reasoning = $snapshot->reasoningBounds($quality);

        // The provider bills four token types and rounds nothing, so each bound is
        // just a usage object that TokenPricer can total exactly.
        $worstCase = [
            'input_text_tokens' => $bounds['max'],
            'input_image_tokens' => $imageTokens,
            'output_tokens' => $outputTokens,
            'reasoning_tokens' => $reasoning['max'],
        ];

        $bestCase = [
            'input_text_tokens' => $bounds['min'],
            'input_image_tokens' => $imageTokens,
            'output_tokens' => $outputTokens,
            'reasoning_tokens' => $reasoning['min'],
        ];

        $worstBreakdown = TokenPricer::breakdown($worstCase, $snapshot->rates);
        $bestBreakdown = TokenPricer::breakdown($bestCase, $snapshot->rates);

        $providerCost = array_sum($worstBreakdown);
        $minProviderCost = array_sum($bestBreakdown);
        $markup = $this->markupPercent();

        $charged = NanoMoney::of($providerCost)->markup($markup)->ceilToCents();

        $breakdown = [];

        foreach (TokenPricer::TOKEN_TYPES as $tokenType) {
            $breakdown[$tokenType] = [
                'tokens' => $worstCase[$tokenType],
                'nanodollars' => $worstBreakdown[$tokenType],
            ];
        }

        return new PriceEstimate(
            providerCostNanodollars: $providerCost,
            minProviderCostNanodollars: $minProviderCost,
            chargedCents: $charged,
            minChargedCents: NanoMoney::of($minProviderCost)->markup($markup)->ceilToCents(),
            breakdown: $breakdown,
            // The hold is the worst case; anything cheaper is released when the
            // generation settles.
            maxChargedCents: $charged,
        );
    }

    /**
     * Markup on top of the provider cost, as configured. Injected only so tests and
     * the admin report can price at a different margin without touching config.
     */
    public function markupPercent(): int
    {
        return $this->markupPercent ?? (int) config('finance.markup_percent', 25);
    }
}
