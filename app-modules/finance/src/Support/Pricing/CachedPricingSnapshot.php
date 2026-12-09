<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Pricing;

use Illuminate\Support\Facades\Cache;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use Throwable;

/**
 * Caches the provider's price list so pricing is not a network call.
 *
 * The store is `rememberForever`: the pricing refresh command (scheduled every ten
 * minutes, and run by hand when rates change) is what rewrites it. That shape
 * matters for the failure mode - if the provider is unreachable the old table stays
 * cached and estimates keep working, because a slightly stale price is a recoverable
 * problem while a broken generate page is not.
 *
 * A snapshot is only ever used to price work that has not been submitted, so
 * serving a cached table can never change what a finished generation is charged.
 */
final class CachedPricingSnapshot implements ProvidesPricingSnapshot
{
    public const DEFAULT_KEY = 'ai:pricing:pixelforge';

    public function __construct(
        private readonly ProvidesPricingSnapshot $source,
        private readonly string $key = self::DEFAULT_KEY,
    ) {}

    public function snapshot(): PricingSnapshot
    {
        $cached = $this->read();

        if (filled($cached)) {
            return $cached;
        }

        $snapshot = $this->source->snapshot();
        $this->write($snapshot);

        return $snapshot;
    }

    /**
     * Forces a fetch and replaces what is cached. When the provider is unreachable
     * this throws and the previously cached table survives untouched.
     */
    public function refresh(): PricingSnapshot
    {
        $snapshot = $this->source->snapshot();
        $this->write($snapshot);

        return $snapshot;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cached(): ?array
    {
        $value = Cache::get($this->key);

        return is_array($value) ? $value : null;
    }

    private function read(): ?PricingSnapshot
    {
        $value = $this->cached();

        if (blank($value)) {
            return null;
        }

        try {
            return PricingSnapshot::fromArray($value);
        } catch (Throwable) {
            // A payload from an older shape is a miss, not an error: refetch.
            return null;
        }
    }

    private function write(PricingSnapshot $snapshot): void
    {
        Cache::forever($this->key, $snapshot->toArray());
    }
}
