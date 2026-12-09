<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PromptEdit\Finance\Support\NanoMoney;
use PromptEdit\Finance\Support\TokenPricer;

/**
 * The numbers below come straight from the Pixelforge docs: the per-1M rates,
 * the exact output-token table and the worked "most a generation can cost"
 * example. Pricing is a pure function of usage x rates, so it is testable
 * without HTTP, a database or the AI SDK.
 */
class TokenPricerTest extends TestCase
{
    /**
     * Rates in force in the docs' pricing example.
     */
    private const RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    #[DataProvider('docsRowProvider')]
    public function test_it_prices_each_token_type_exactly(int $tokens, string $rate, int $nanodollars): void
    {
        $this->assertSame($nanodollars, TokenPricer::costNanodollars($tokens, $rate));
    }

    /**
     * @return array<string, array{int, string, int}>
     */
    public static function docsRowProvider(): array
    {
        return [
            // 115 input text tokens x $5.00 = $0.000575000
            'input text at maximum' => [115, '5.00', 575_000],
            // 1,530 input image tokens (2 x 765) x $10.00 = $0.015300000
            'input image' => [1_530, '10.00', 15_300_000],
            // 6,450 output tokens (high, 1536x1024) x $40.00 = $0.258000000
            'output' => [6_450, '40.00', 258_000_000],
            // 8,000 reasoning tokens x $12.50 = $0.100000000
            'reasoning' => [8_000, '12.50', 100_000_000],
            'no tokens' => [0, '40.00', 0],
            // "one token at $1.00 per 1M is $0.000001"
            'single token at one dollar' => [1, '1.00', 1_000],
            'fractional rate string' => [3, '0.33', 990],
        ];
    }

    public function test_it_sums_the_docs_worked_example_to_the_documented_maximum(): void
    {
        $usage = [
            'input_text_tokens' => 115,
            'input_image_tokens' => 1_530,
            'output_tokens' => 6_450,
            'reasoning_tokens' => 8_000,
        ];

        $this->assertSame(373_875_000, TokenPricer::totalNanodollars($usage, self::RATES));
        $this->assertSame('0.373875000', TokenPricer::cost($usage, self::RATES)->toUsdString(9));
    }

    public function test_it_reproduces_the_succeeded_generation_from_the_docs(): void
    {
        $usage = [
            'input_text_tokens' => 12,
            'input_image_tokens' => 765,
            'output_tokens' => 6_450,
            'reasoning_tokens' => 3_184,
            'total_tokens' => 10_411,
        ];

        $cost = TokenPricer::cost($usage, self::RATES);

        // 60,000 + 7,650,000 + 258,000,000 + 39,800,000 nanodollars
        $this->assertSame(305_510_000, $cost->toInt());
        $this->assertSame('0.305510000', $cost->toUsdString(9));
    }

    public function test_it_reports_a_per_type_breakdown(): void
    {
        $usage = [
            'input_text_tokens' => 115,
            'input_image_tokens' => 1_530,
            'output_tokens' => 6_450,
            'reasoning_tokens' => 8_000,
        ];

        $this->assertSame([
            'input_text_tokens' => 575_000,
            'input_image_tokens' => 15_300_000,
            'output_tokens' => 258_000_000,
            'reasoning_tokens' => 100_000_000,
        ], TokenPricer::breakdown($usage, self::RATES));
    }

    public function test_it_treats_missing_usage_or_rates_as_free(): void
    {
        $this->assertSame(0, TokenPricer::totalNanodollars([], []));
        $this->assertSame(
            258_000_000,
            TokenPricer::totalNanodollars(['output_tokens' => 6_450], self::RATES),
        );
        $this->assertSame(
            0,
            TokenPricer::totalNanodollars(['output_tokens' => 6_450], []),
        );
    }

    public function test_it_accepts_numeric_token_counts_and_int_rates(): void
    {
        $this->assertSame(575_000, TokenPricer::totalNanodollars(
            ['input_text_tokens' => '115'],
            ['input_text_tokens' => 5],
        ));
    }

    public function test_it_truncates_below_one_nanodollar_instead_of_drifting(): void
    {
        // 1 token at $0.0001 per 1M = 0.1 nanodollars.
        $this->assertSame(0, TokenPricer::costNanodollars(1, '0.0001'));
        // 11 tokens at $0.0001 per 1M = 1.1 nanodollars.
        $this->assertSame(1, TokenPricer::costNanodollars(11, '0.0001'));
    }

    public function test_it_returns_a_nan_money_value_object(): void
    {
        $cost = TokenPricer::cost(['output_tokens' => 6_450], self::RATES);

        $this->assertInstanceOf(NanoMoney::class, $cost);
        $this->assertSame(258_000_000, $cost->toInt());
    }

    public function test_the_four_token_types_are_the_ones_the_provider_bills(): void
    {
        $this->assertSame([
            'input_text_tokens',
            'input_image_tokens',
            'output_tokens',
            'reasoning_tokens',
        ], TokenPricer::TOKEN_TYPES);
    }
}
