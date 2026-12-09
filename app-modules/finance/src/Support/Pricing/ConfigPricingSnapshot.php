<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Pricing;

use InvalidArgumentException;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;

/**
 * The snapshot built from configuration, with no provider involved.
 *
 * `finance` must stay testable and bootable on its own, and the generate page must
 * still show a price if the pricing endpoint is unreachable on a cold cache. Both
 * needs are met by reading the documented fallback table out of config/finance.php.
 *
 * The pixelforge module overrides this binding with an HTTP-backed source wrapped in
 * CachedPricingSnapshot, so in a full application stack the real rates win and this
 * is only the floor beneath them.
 */
final class ConfigPricingSnapshot implements ProvidesPricingSnapshot
{
    public function snapshot(): PricingSnapshot
    {
        $pricing = config('finance.fallback_pricing');

        if (! is_array($pricing)) {
            throw new InvalidArgumentException('finance.fallback_pricing is not configured, so a snapshot cannot be built from config.');
        }

        return PricingSnapshot::fromPayload($pricing);
    }
}
