<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\CachedPricingSnapshot;
use PromptEdit\Finance\Support\ConfigPricingSnapshot;
use PromptEdit\Finance\Support\PricingSnapshot;
use RuntimeException;
use Tests\TestCase;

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
class CachedPricingSnapshotTest extends TestCase
{
    private const KEY = 'ai:pricing:test';

    private PricingSnapshot $snapshot;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) file_get_contents(__DIR__.'/../fixtures/pricing.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->snapshot = PricingSnapshot::fromPayload($payload);
    }

    /**
     * A source that counts calls and starts failing from the requested call on.
     */
    private function source(int $failsFromCall = 99, ?PricingSnapshot $second = null): ProvidesPricingSnapshot
    {
        return new class($this->snapshot, $failsFromCall, $second) implements ProvidesPricingSnapshot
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

    private function cached(ProvidesPricingSnapshot $source): CachedPricingSnapshot
    {
        return new CachedPricingSnapshot($source, self::KEY);
    }

    #[Test]
    public function it_asks_the_provider_once_and_serves_the_rest_from_the_cache(): void
    {
        $source = $this->source();
        $cached = $this->cached($source);

        $this->assertSame(6450, $cached->snapshot()->outputTokens('high', '1536x1024'));
        $this->assertSame(6450, $cached->snapshot()->outputTokens('high', '1536x1024'));
        $this->assertSame(1, $source->calls);
    }

    #[Test]
    public function a_failed_refresh_leaves_the_last_good_snapshot_serving_estimates(): void
    {
        $source = $this->source(failsFromCall: 2);
        $cached = $this->cached($source);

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
    }

    #[Test]
    public function it_reports_the_failure_when_there_is_nothing_cached_yet(): void
    {
        $cached = $this->cached($this->source(failsFromCall: 1));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unreachable');

        $cached->snapshot();
    }

    #[Test]
    public function refresh_replaces_what_is_cached(): void
    {
        $source = $this->source();
        $cached = $this->cached($source);

        $cached->snapshot();

        $cheaper = PricingSnapshot::fromArray([
            ...$this->snapshot->toArray(),
            'output' => ['high' => ['1536x1024' => 3000]],
        ]);

        $this->assertSame(3000, $this->cached($this->source(second: $cheaper))->refresh()->outputTokens('high', '1536x1024'));
        $this->assertSame(3000, $cached->snapshot()->outputTokens('high', '1536x1024'));
    }

    #[Test]
    public function a_corrupted_cache_entry_is_replaced_instead_of_being_served(): void
    {
        cache()->put(self::KEY, ['rates' => ['output_tokens' => '40.00']], 86_400);

        $source = $this->source();
        $snapshot = $this->cached($source)->snapshot();

        $this->assertSame(1, $source->calls);
        $this->assertSame(6450, $snapshot->outputTokens('high', '1536x1024'));
    }

    #[Test]
    public function the_configuration_fallback_carries_the_same_numbers_as_the_documented_endpoint(): void
    {
        $snapshot = (new ConfigPricingSnapshot)->snapshot();

        $this->assertSame($this->snapshot->toArray(), $snapshot->toArray());
    }

    #[Test]
    public function the_configuration_fallback_can_be_switched_off(): void
    {
        config(['finance.fallback_pricing' => null]);

        $this->expectException(InvalidArgumentException::class);

        (new ConfigPricingSnapshot)->snapshot();
    }
}
