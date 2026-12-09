<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support\Pricing;

use Illuminate\Support\Facades\Log;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\PricingSnapshot;
use Throwable;

/**
 * Keeps pricing available when the price list cannot be read.
 *
 * Installing this module moves finance's price source from a config table to an HTTP endpoint, and a
 * source that can fail is strictly less available than one that cannot. The failure this guards is the
 * specific and realistic one - a cold cache during a provider outage, when the generate page would
 * otherwise 500 while asking what a picture costs - and the answer is the table finance documents as
 * the floor beneath the real one: slightly stale prices are a recoverable problem, a broken page is not.
 *
 * It belongs above `CachedPricingSnapshot` rather than inside it. `refresh()` has to keep throwing, or
 * the scheduled refresh would publish this floor over the provider's last good table every time the
 * endpoint had a bad minute, and an outage would look like a price change in the next invoice.
 */
final class FallbackPricingSnapshot implements ProvidesPricingSnapshot
{
    public function __construct(
        private readonly ProvidesPricingSnapshot $primary,
        private readonly ProvidesPricingSnapshot $floor,
    ) {}

    /**
     * @throws Throwable when neither the provider nor the configured floor can produce a table
     */
    public function snapshot(): PricingSnapshot
    {
        try {
            return $this->primary->snapshot();
        } catch (Throwable $unavailable) {
            // Logged rather than swallowed: estimates priced off a placeholder table are correct only
            // until the provider changes a rate, and the only record that this began is here.
            Log::warning('Pixelforge pricing is unavailable; estimating from the configured fallback table.', [
                'exception' => $unavailable::class,
                'message' => $unavailable->getMessage(),
            ]);

            return $this->floor->snapshot();
        }
    }
}
