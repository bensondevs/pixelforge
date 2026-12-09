<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature\Support\Pricing;

use InvalidArgumentException;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\CachedPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\ConfigPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\PricingSnapshot;
use PromptEdit\Finance\Tests\Support\PricingFixture;
use RuntimeException;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The price list comes over the network, which is exactly why it must not sit on the
 * request path of "how much will this cost me?": it is fetched once, cached, and only
 * rewritten by the refresh command (scheduled every ten minutes).
 *
 * The property that makes an outage survivable is that a failed refresh leaves the
 * cached table in place rather than clearing it. Estimates then keep working off
 * yesterday's rates - which is safe, because a generation is settled from the rates
 * stored on it, not from whatever the endpoint says later.
 */
const PRICING_CACHE_KEY = 'ai:pricing:test';

/**
 * A source that counts calls and starts failing from the requested call on.
 */
function countingPricingSource(int $failsFromCall = 99, ?PricingSnapshot $second = null): ProvidesPricingSnapshot
{
    $snapshot = PricingFixture::snapshot();

    return new class($snapshot, $failsFromCall, $second) implements ProvidesPricingSnapshot
    {
        public int $calls = 0;

        public function __construct(
            private readonly PricingSnapshot $first,
            private readonly int $failsFromCall,
            private readonly ?PricingSnapshot $second,
        ) {}

        public function snapshot(): PricingSnapshot
        {
            $this->calls++;

            if ($this->calls >= $this->failsFromCall) {
                throw new RuntimeException('Pixelforge pricing endpoint unreachable.');
            }

            return $this->second ?? $this->first;
        }
    };
}

function cachedPricing(ProvidesPricingSnapshot $source): CachedPricingSnapshot
{
    return new CachedPricingSnapshot($source, PRICING_CACHE_KEY);
}

it('asks the provider once and serves the rest from the cache', function () {
    $source = countingPricingSource();
    $cached = cachedPricing($source);

    $this->assertSame(6450, $cached->snapshot()->outputTokens('high', '1536x1024'));
    $this->assertSame(6450, $cached->snapshot()->outputTokens('high', '1536x1024'));
    $this->assertSame(1, $source->calls);
});

it('a failed refresh leaves the last good snapshot serving estimates', function () {
    $source = countingPricingSource(failsFromCall: 2);
    $cached = cachedPricing($source);

    $cached->snapshot();

    try {
        $cached->refresh();
        $this->fail('Expected the transport failure to surface from an explicit refresh.');
    } catch (RuntimeException $exception) {
        $this->assertStringContainsString('unreachable', $exception->getMessage());
    }

    // The cache was not cleared on the way out, so pricing still works.
    $fallback = $cached->snapshot();

    $this->assertSame(2, $source->calls);
    $this->assertSame('40.00', $fallback->rate('output_tokens'));
    $this->assertSame(765, $fallback->perReferenceImage);
});

it('reports the failure when there is nothing cached yet', function () {
    $cached = cachedPricing(countingPricingSource(failsFromCall: 1));

    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('unreachable');

    $cached->snapshot();
});

it('refresh replaces what is cached', function () {
    $source = countingPricingSource();
    $cached = cachedPricing($source);

    $cached->snapshot();

    $cheaper = PricingSnapshot::fromArray([
        ...PricingFixture::snapshot()->toArray(),
        'output' => ['high' => ['1536x1024' => 3000]],
    ]);

    $this->assertSame(3000, cachedPricing(countingPricingSource(second: $cheaper))->refresh()->outputTokens('high', '1536x1024'));
    $this->assertSame(3000, $cached->snapshot()->outputTokens('high', '1536x1024'));
});

it('a corrupted cache entry is replaced instead of being served', function () {
    cache()->put(PRICING_CACHE_KEY, ['rates' => ['output_tokens' => '40.00']], 86_400);

    $source = countingPricingSource();
    $snapshot = cachedPricing($source)->snapshot();

    $this->assertSame(1, $source->calls);
    $this->assertSame(6450, $snapshot->outputTokens('high', '1536x1024'));
});

it('the configuration fallback carries the same numbers as the documented endpoint', function () {
    $snapshot = (new ConfigPricingSnapshot)->snapshot();

    $this->assertSame(PricingFixture::snapshot()->toArray(), $snapshot->toArray());
});

it('the configuration fallback can be switched off', function () {
    config(['finance.fallback_pricing' => null]);

    $this->expectException(InvalidArgumentException::class);

    (new ConfigPricingSnapshot)->snapshot();
});
