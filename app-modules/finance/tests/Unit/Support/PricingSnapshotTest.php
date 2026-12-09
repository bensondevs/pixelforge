<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Support;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use PromptEdit\Finance\Support\PricingSnapshot;

/**
 * The snapshot is the only place the provider's pricing document enters the
 * application, so these tests read the payload exactly as GET /v1/pricing
 * returns it (tests/fixtures/pricing.json) and assert the numbers the docs print
 * alongside it. Nothing here touches HTTP: the transport lives behind
 * ProvidesPricingSnapshot.
 */
class PricingSnapshotTest extends TestCase
{
    private static function docsPayload(): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) file_get_contents(__DIR__.'/../../fixtures/pricing.json'), true, flags: JSON_THROW_ON_ERROR);

        return $payload;
    }

    private function snapshot(): PricingSnapshot
    {
        return PricingSnapshot::fromPayload(self::docsPayload());
    }

    #[Test]
    public function it_reads_the_rates_the_docs_publish(): void
    {
        $this->assertSame([
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ], $this->snapshot()->rates);
    }

    #[Test]
    public function it_reads_the_token_counting_rules(): void
    {
        $snapshot = $this->snapshot();

        $this->assertSame(4, $snapshot->charactersPerTextToken);
        $this->assertSame(0.15, $snapshot->textTokenVariance);
        $this->assertSame(765, $snapshot->perReferenceImage);
    }

    #[Test]
    public function it_holds_the_output_token_table_by_quality_and_size(): void
    {
        $snapshot = $this->snapshot();

        $this->assertSame(6450, $snapshot->outputTokens('high', '1536x1024'));
        $this->assertSame(6450, $snapshot->outputTokens('high', '1024x1536'));
        $this->assertSame(4300, $snapshot->outputTokens('high', '1024x1024'));
        $this->assertSame(1650, $snapshot->outputTokens('medium', '1024x1536'));
        $this->assertSame(1100, $snapshot->outputTokens('medium', '1024x1024'));
        $this->assertSame(420, $snapshot->outputTokens('low', '1536x1024'));
        $this->assertSame(280, $snapshot->outputTokens('low', '1024x1024'));
    }

    #[Test]
    public function it_holds_the_reasoning_range_per_quality(): void
    {
        $this->assertSame(['min' => 0, 'max' => 500], $this->snapshot()->reasoningBounds('low'));
        $this->assertSame(['min' => 200, 'max' => 2000], $this->snapshot()->reasoningBounds('medium'));
        $this->assertSame(['min' => 1000, 'max' => 8000], $this->snapshot()->reasoningBounds('high'));
    }

    #[Test]
    public function it_estimates_text_tokens_at_one_token_per_four_characters(): void
    {
        $snapshot = $this->snapshot();

        // The docs count Unicode characters, not bytes: 8 two-byte accents are
        // still 8 characters, so 2 tokens.
        $this->assertSame(100, $snapshot->estimatedTextTokens(400));
        $this->assertSame(2, $snapshot->estimatedTextTokens(mb_strlen('éééééééé')));
        $this->assertSame(1, $snapshot->estimatedTextTokens(1));
        $this->assertSame(1, $snapshot->estimatedTextTokens(4));
        $this->assertSame(2, $snapshot->estimatedTextTokens(5));
        $this->assertSame(0, $snapshot->estimatedTextTokens(0));
    }

    #[Test]
    public function it_bounds_text_tokens_within_the_documented_variance(): void
    {
        $snapshot = $this->snapshot();

        // 400 characters => 100 estimated, and the real count is within 15% either way.
        $this->assertSame(['min' => 85, 'max' => 115], $snapshot->textTokenBounds(400));
        // 100 characters => 25 estimated => 21.25 .. 28.75, floored and ceiled.
        $this->assertSame(['min' => 21, 'max' => 29], $snapshot->textTokenBounds(100));
        $this->assertSame(['min' => 0, 'max' => 0], $snapshot->textTokenBounds(0));
    }

    #[Test]
    public function it_keeps_token_bounds_exact_for_counts_where_floats_would_round_wrong(): void
    {
        $snapshot = $this->snapshot();

        // 80 characters is 20 estimated tokens, which is 17 at -15% and 23 at
        // +15% exactly. Float arithmetic on 0.85/1.15 lands either side of those
        // integers, so this is the regression guard for that.
        $this->assertSame(['min' => 17, 'max' => 23], $snapshot->textTokenBounds(80));
        // 68 characters is 17 tokens: 14.45 and 19.55, floored and ceiled.
        $this->assertSame(['min' => 14, 'max' => 20], $snapshot->textTokenBounds(68));
        // A one-token prompt can legitimately be billed as zero tokens.
        $this->assertSame(['min' => 0, 'max' => 2], $snapshot->textTokenBounds(4));
    }

    #[Test]
    public function it_normalises_the_rates_it_was_given(): void
    {
        $snapshot = PricingSnapshot::fromPayload([
            'rates' => ['output_tokens' => 40, 'input_text_tokens' => '5.00'],
            'tokens' => self::docsPayload()['tokens'],
        ]);

        $this->assertSame('40.00', $snapshot->rate('output_tokens'));
        $this->assertSame('5.00', $snapshot->rate('input_text_tokens'));
        $this->assertNull($snapshot->rate('reasoning_tokens'));
    }

    #[Test]
    public function it_survives_a_round_trip_through_its_array_form(): void
    {
        $snapshot = $this->snapshot();
        $restored = PricingSnapshot::fromArray($snapshot->toArray());

        $this->assertSame($snapshot->toArray(), $restored->toArray());
        $this->assertSame(6450, $restored->outputTokens('high', '1536x1024'));
        $this->assertSame(['min' => 1000, 'max' => 8000], $restored->reasoningBounds('high'));
        $this->assertSame('12.50', $restored->rate('reasoning_tokens'));
    }

    #[Test]
    public function it_refuses_a_payload_without_rates(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/rates/');

        PricingSnapshot::fromPayload(['tokens' => self::docsPayload()['tokens']]);
    }

    #[Test]
    public function it_refuses_a_payload_that_does_not_describe_the_usd_per_million_unit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/per_1m_tokens/');

        PricingSnapshot::fromPayload([
            'unit' => 'per_token',
            'rates' => self::docsPayload()['rates'],
            'tokens' => self::docsPayload()['tokens'],
        ]);
    }

    #[Test]
    #[DataProvider('unsupportedLookupProvider')]
    public function it_reports_when_a_combination_is_not_in_the_table(string $quality, string $size): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->snapshot()->outputTokens($quality, $size);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unsupportedLookupProvider(): array
    {
        return [
            'unknown size' => ['high', '2048x2048'],
            'unknown quality' => ['ultra', '1024x1024'],
        ];
    }

    #[Test]
    public function it_refuses_a_snapshot_without_a_token_table(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/output token table/');

        PricingSnapshot::fromArray([
            'rates' => self::docsPayload()['rates'],
            'reasoning' => self::docsPayload()['tokens']['reasoning'],
        ]);
    }

    #[Test]
    public function it_reports_when_a_quality_has_no_reasoning_range(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->snapshot()->reasoningBounds('ultra');
    }
}
