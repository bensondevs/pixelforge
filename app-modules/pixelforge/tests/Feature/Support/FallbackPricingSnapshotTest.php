<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Support;

use Illuminate\Support\Facades\Log;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\ConfigPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\PricingSnapshot;
use PromptEdit\Pixelforge\Exceptions\PixelforgeOverloaded;
use PromptEdit\Pixelforge\Support\FallbackPricingSnapshot;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use RuntimeException;
use Tests\TestCase;
use Throwable;

uses(TestCase::class);

/**
 * A price list that either answers with a table or fails.
 *
 * The decorator's whole job is branching between two sources, so the tests need to dial each side of
 * that branch independently - which needs neither a network nor a cache.
 */
function pricingSource(?PricingSnapshot $snapshot = null, ?Throwable $failure = null): ProvidesPricingSnapshot
{
    return new class($snapshot, $failure) implements ProvidesPricingSnapshot
    {
        public int $calls = 0;

        public function __construct(
            private readonly ?PricingSnapshot $snapshot,
            private readonly ?Throwable $failure,
        ) {}

        public function snapshot(): PricingSnapshot
        {
            $this->calls++;

            if ($this->failure !== null) {
                throw $this->failure;
            }

            return $this->snapshot ?? PricingSnapshot::fromPayload(PixelforgeFixture::payload('pricing'));
        }
    };
}

it('hands back the provider table whenever the provider answers', function () {
    $primary = pricingSource();
    $floor = pricingSource();

    $snapshot = (new FallbackPricingSnapshot($primary, $floor))->snapshot();

    expect($snapshot->rate('output_tokens'))->toBe('40.00')
        ->and($primary->calls)->toBe(1)
        ->and($floor->calls)->toBe(0);
});

it('estimates from the floor when the provider cannot be reached', function () {
    Log::spy();

    $primary = pricingSource(failure: new PixelforgeOverloaded('Pixelforge is overloaded.'));
    $floor = pricingSource(new PricingSnapshot(
        rates: ['output_tokens' => '39.00'],
        output: ['high' => ['1024x1024' => 4300]],
        reasoning: ['high' => ['min' => 1000, 'max' => 8000]],
    ));

    $snapshot = (new FallbackPricingSnapshot($primary, $floor))->snapshot();

    expect($snapshot->rate('output_tokens'))->toBe('39.00');

    // Silent degradation is how a pricing outage ends up looking like a rounding bug for months, so
    // the one thing this class owes the operator is a record that the fallback was ever used.
    Log::shouldHaveReceived('warning')->once();
});

it('still fails when the floor cannot produce a table either', function () {
    $this->expectException(RuntimeException::class);

    new FallbackPricingSnapshot(
        pricingSource(failure: new RuntimeException('Pixelforge did not answer.')),
        pricingSource(failure: new RuntimeException('finance.fallback_pricing is not configured.')),
    )->snapshot();
});

it('falls back to finance\'s own config reading, which is the table it documented as the floor', function () {
    Log::spy();

    $snapshot = (new FallbackPricingSnapshot(
        pricingSource(failure: new PixelforgeOverloaded('Pixelforge is overloaded.')),
        new ConfigPricingSnapshot,
    ))->snapshot();

    expect($snapshot->rate('output_tokens'))->toBe(config('finance.fallback_pricing.rates.output_tokens'));
});
