<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support\Pricing;

use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\PricingSnapshot;
use PromptEdit\Pixelforge\Gateway\Http\PricingHttpClient;

/**
 * The price list, taken from the provider instead of from a config file.
 *
 * Pixelforge publishes rates at `GET /v1/pricing` and warns that they change, so a table typed into
 * `config/finance.php` is a claim about somebody else's pricing that nobody has to keep true. This
 * class is where that claim stops being local: the numbers finance multiplies come from the same
 * endpoint the invoice will.
 *
 * It is deliberately not the implementation the contract resolves to on its own. A snapshot is read
 * on every estimate, and this class makes a request per call - the module therefore binds
 * `CachedPricingSnapshot` around it, so the network is crossed when the scheduled refresh says so and
 * not when a user asks what a picture would cost.
 */
final class HttpPricingSnapshot implements ProvidesPricingSnapshot
{
    public function __construct(private readonly PricingHttpClient $pricing) {}

    /**
     * @throws \PromptEdit\Pixelforge\Exceptions\ProviderException when the endpoint cannot be read
     */
    public function snapshot(): PricingSnapshot
    {
        return $this->pricing->current()->toSnapshot();
    }
}
