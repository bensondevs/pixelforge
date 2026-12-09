<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Contracts;

use PromptEdit\Finance\Support\Pricing\PricingSnapshot;

/**
 * Where the money module gets the provider's price list.
 *
 * `finance` never knows which provider it is pricing or how the table was fetched
 * - the pixelforge module binds an implementation that reads `GET /v1/pricing`
 * through the AI SDK's HTTP layer, and tests bind a fixture. Keeping the seam here
 * is what stops rate lookup from leaking into credit arithmetic.
 */
interface ProvidesPricingSnapshot
{
    /**
     * The rate and token tables to price with right now.
     *
     * Implementations are expected to be cheap: pricing is read on every estimate
     * request, and a generation that is already running must be settled from the
     * rates stored on it, never from this method.
     *
     * @throws \Throwable when no usable table is available at all
     */
    public function snapshot(): PricingSnapshot;
}
