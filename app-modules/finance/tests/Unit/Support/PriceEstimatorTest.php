<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Support;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\NanoMoney;
use PromptEdit\Finance\Support\PriceEstimator;
use PromptEdit\Finance\Support\PricingSnapshot;
use Tests\TestCase;

/**
 * The estimator is the whole billing story in one pure function: given a prompt,
 * a size, a quality and a reference-image count, what is the most Pixelforge
 * could charge us, and therefore what do we hold against the user's balance?
 *
 * Every expectation below is worked out by hand from the docs' pricing tables,
 * including the "most a generation can cost" example:
 * high / 1536x1024 / 400 characters / 2 reference images
 * => 115 + 1,530 + 6,450 + 8,000 tokens
 * => 575,000 + 15,300,000 + 258,000,000 + 100,000,000 nanodollars
 * => 373,875,000 nano ($0.373875)
 * => x1.25 = 467,343,750 nano = 46.734375 cents, held as 47 cents.
 */
class PriceEstimatorTest extends TestCase
{
    private PricingSnapshot $snapshot;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) file_get_contents(__DIR__.'/../../fixtures/pricing.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->snapshot = PricingSnapshot::fromPayload($payload);
    }

    private function estimator(?int $markupPercent = null): PriceEstimator
    {
        $snapshot = $this->snapshot;

        return new PriceEstimator(
            new class($snapshot) implements ProvidesPricingSnapshot
            {
                public function __construct(private readonly PricingSnapshot $snapshot) {}

                public function snapshot(): PricingSnapshot
                {
                    return $this->snapshot;
                }
            },
            $markupPercent,
        );
    }

    #[Test]
    public function it_reproduces_the_documented_worst_case_generation(): void
    {
        $estimate = $this->estimator()->estimate(
            prompt: str_repeat('a', 400),
            size: '1536x1024',
            quality: 'high',
            referenceImages: 2,
        );

        $this->assertSame(373_875_000, $estimate->providerCostNanodollars);
        $this->assertSame('0.373875000', $estimate->providerCost()->toUsdString(9));
        $this->assertSame(47, $estimate->chargedCents);
        $this->assertSame(47, $estimate->maxChargedCents);

        $this->assertSame([
            'input_text_tokens' => ['tokens' => 115, 'nanodollars' => 575_000],
            'input_image_tokens' => ['tokens' => 1_530, 'nanodollars' => 15_300_000],
            'output_tokens' => ['tokens' => 6_450, 'nanodollars' => 258_000_000],
            'reasoning_tokens' => ['tokens' => 8_000, 'nanodollars' => 100_000_000],
        ], $estimate->breakdown);
    }

    #[Test]
    public function it_also_reports_the_cheapest_the_same_generation_can_be(): void
    {
        $estimate = $this->estimator()->estimate(
            prompt: str_repeat('a', 400),
            size: '1536x1024',
            quality: 'high',
            referenceImages: 2,
        );

        // 85 text tokens + 1,530 image + 6,450 output + 1,000 reasoning.
        $this->assertSame(286_225_000, $estimate->minProviderCostNanodollars);
        $this->assertSame(36, $estimate->minChargedCents);
        $this->assertLessThanOrEqual($estimate->chargedCents, $estimate->minChargedCents);
    }

    #[Test]
    public function it_bills_seventy_six_five_tokens_for_every_reference_image(): void
    {
        $two = $this->estimator()->estimate(str_repeat('a', 400), '1536x1024', 'high', 2);
        $four = $this->estimator()->estimate(str_repeat('a', 400), '1536x1024', 'high', 4);

        $this->assertSame(3_060, $four->breakdown['input_image_tokens']['tokens']);
        $this->assertSame(30_600_000, $four->breakdown['input_image_tokens']['nanodollars']);
        // Two more images is 1,530 more tokens at $10.00/1M = 15,300,000 nano,
        // which lifts the worst case from 47 to 49 cents.
        $this->assertSame(389_175_000, $four->providerCostNanodollars);
        $this->assertSame(49, $four->chargedCents);
        $this->assertSame(15_300_000, $four->providerCostNanodollars - $two->providerCostNanodollars);
    }

    #[Test]
    public function it_holds_nothing_for_reference_images_when_there_are_none(): void
    {
        $estimate = $this->estimator()->estimate(str_repeat('a', 100), '1024x1536', 'medium');

        $this->assertSame(0, $estimate->breakdown['input_image_tokens']['tokens']);
        $this->assertSame(0, $estimate->breakdown['input_image_tokens']['nanodollars']);
    }

    #[Test]
    public function it_uses_the_exact_output_token_table_for_the_requested_quality_and_size(): void
    {
        $medium = $this->estimator()->estimate(str_repeat('a', 100), '1024x1536', 'medium');

        // 100 characters => 25 estimated tokens => 21 .. 29, and medium/1024x1536
        // is 1,650 output tokens with a 200 .. 2,000 reasoning band.
        $this->assertSame(66_000_000, $medium->breakdown['output_tokens']['nanodollars']);
        $this->assertSame(91_145_000, $medium->providerCostNanodollars);
        $this->assertSame(12, $medium->chargedCents);
        $this->assertSame(68_605_000, $medium->minProviderCostNanodollars);
        $this->assertSame(9, $medium->minChargedCents);
    }

    #[Test]
    public function it_counts_prompt_characters_not_bytes(): void
    {
        $accented = str_repeat('é', 8);

        $estimate = $this->estimator()->estimate($accented, '1024x1024', 'low');

        // 8 characters => 2 estimated tokens => 1 .. 3, and low quality has a
        // 0 .. 500 reasoning band.
        $this->assertSame(280, $estimate->breakdown['output_tokens']['tokens']);
        $this->assertSame(3, $estimate->breakdown['input_text_tokens']['tokens']);
        $this->assertSame(17_465_000, $estimate->providerCostNanodollars);
        $this->assertSame(3, $estimate->chargedCents);
        $this->assertSame(11_205_000, $estimate->minProviderCostNanodollars);
        $this->assertSame(2, $estimate->minChargedCents);
    }

    #[Test]
    public function an_empty_prompt_still_costs_the_output_and_reasoning_of_the_requested_quality(): void
    {
        $estimate = $this->estimator()->estimate('', '1024x1024', 'high');

        $this->assertSame(0, $estimate->breakdown['input_text_tokens']['tokens']);
        $this->assertSame(272_000_000, $estimate->providerCostNanodollars);
        // 340,000,000 nano is exactly 34 cents, and a whole cent is never rounded up.
        $this->assertSame(34, $estimate->chargedCents);
        $this->assertSame(24, $estimate->minChargedCents);
    }

    #[Test]
    public function it_rounds_the_charge_up_so_the_app_never_collects_less_than_it_paid(): void
    {
        $estimate = $this->estimator(markupPercent: 25)->estimate(str_repeat('a', 1), '1024x1024', 'low');

        // The worst case is 17,460,000 nano, so a 25% markup is 21,825,000 nano:
        // 3 cents is the smallest whole-cent charge that still covers the provider.
        $markedUp = $estimate->providerCost()->markup(25);

        $this->assertSame(21_825_000, $markedUp->toInt());
        $this->assertTrue($markedUp->isLessThanOrEqual(NanoMoney::fromCents($estimate->chargedCents)));
        $this->assertTrue($markedUp->isGreaterThan(NanoMoney::fromCents($estimate->chargedCents - 1)));
    }

    #[Test]
    public function the_markup_comes_from_configuration(): void
    {
        $withoutMarkup = $this->estimator(markupPercent: 0)
            ->estimate(str_repeat('a', 400), '1536x1024', 'high', 2);

        // 373,875,000 nano is 37.3875 cents, held as 38.
        $this->assertSame(373_875_000, $withoutMarkup->providerCostNanodollars);
        $this->assertSame(38, $withoutMarkup->chargedCents);

        config(['finance.markup_percent' => 50]);

        $fromConfig = $this->estimator()
            ->estimate(str_repeat('a', 400), '1536x1024', 'high', 2);

        // 373,875,000 x 1.5 = 560,812,500 nano = 56.08125 cents.
        $this->assertSame(57, $fromConfig->chargedCents);
    }

    #[Test]
    public function it_can_price_against_a_snapshot_that_is_not_the_current_one(): void
    {
        // Settling a generation must use the rates frozen at creation time, so an
        // older snapshot has to stay usable.
        $older = PricingSnapshot::fromArray([
            'rates' => [
                'input_text_tokens' => '5.00',
                'input_image_tokens' => '10.00',
                'output_tokens' => '20.00',
                'reasoning_tokens' => '12.50',
            ],
            'characters_per_text_token' => 4,
            'text_token_variance' => 0.15,
            'per_reference_image' => 765,
            'output' => ['high' => ['1536x1024' => 6450]],
            'reasoning' => ['high' => ['min' => 1000, 'max' => 8000]],
        ]);

        $estimate = $this->estimator()->estimate(
            prompt: str_repeat('a', 400),
            size: '1536x1024',
            quality: 'high',
            referenceImages: 2,
            snapshot: $older,
        );

        $this->assertSame(129_000_000, $estimate->breakdown['output_tokens']['nanodollars']);
        $this->assertSame(244_875_000, $estimate->providerCostNanodollars);
    }

    #[Test]
    public function it_rejects_a_size_the_pricing_table_does_not_offer(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('2048x2048');

        $this->estimator()->estimate('a prompt', '2048x2048', 'high');
    }

    #[Test]
    public function it_rejects_a_negative_reference_image_count(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->estimator()->estimate('a prompt', '1024x1024', 'high', -1);
    }

    #[Test]
    public function it_is_resolvable_from_the_container_with_the_configured_fallback_snapshot(): void
    {
        $estimate = app(PriceEstimator::class)->estimate(str_repeat('a', 400), '1536x1024', 'high', 2);

        $this->assertSame(373_875_000, $estimate->providerCostNanodollars);
        $this->assertSame(47, $estimate->chargedCents);
    }

    #[Test]
    public function it_serialises_for_inertia(): void
    {
        $estimate = $this->estimator()->estimate(str_repeat('a', 400), '1536x1024', 'high', 2);

        $this->assertSame([
            'providerCostNanodollars' => 373_875_000,
            'minProviderCostNanodollars' => 286_225_000,
            'providerCostUsd' => '0.373875000',
            'chargedCents' => 47,
            'minChargedCents' => 36,
            'maxChargedCents' => 47,
            'charged' => '$0.47',
            'minCharged' => '$0.36',
            'breakdown' => [
                'input_text_tokens' => ['tokens' => 115, 'nanodollars' => 575_000, 'usd' => '0.000575000'],
                'input_image_tokens' => ['tokens' => 1_530, 'nanodollars' => 15_300_000, 'usd' => '0.015300000'],
                'output_tokens' => ['tokens' => 6_450, 'nanodollars' => 258_000_000, 'usd' => '0.258000000'],
                'reasoning_tokens' => ['tokens' => 8_000, 'nanodollars' => 100_000_000, 'usd' => '0.100000000'],
            ],
        ], $estimate->toArray());
    }
}
