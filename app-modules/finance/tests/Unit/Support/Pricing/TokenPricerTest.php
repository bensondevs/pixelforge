<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Support\Pricing;

use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Finance\Support\Pricing\TokenPricer;

/**
 * The numbers below come straight from the Pixelforge docs: the per-1M rates,
 * the exact output-token table and the worked "most a generation can cost"
 * example. Pricing is a pure function of usage x rates, so it is testable
 * without HTTP, a database or the AI SDK.
 */

/**
 * Rates in force in the docs' pricing example.
 */
const RATES = [
    'input_text_tokens' => '5.00',
    'input_image_tokens' => '10.00',
    'output_tokens' => '40.00',
    'reasoning_tokens' => '12.50',
];

it('prices each token type exactly', function (int $tokens, string $rate, int $nanodollars) {
    $this->assertSame($nanodollars, TokenPricer::costNanodollars($tokens, $rate));
})->with([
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
]);

it('sums the docs worked example to the documented maximum', function () {
    $usage = [
        'input_text_tokens' => 115,
        'input_image_tokens' => 1_530,
        'output_tokens' => 6_450,
        'reasoning_tokens' => 8_000,
    ];

    $this->assertSame(373_875_000, TokenPricer::totalNanodollars($usage, RATES));
    $this->assertSame('0.373875000', TokenPricer::cost($usage, RATES)->toUsdString(9));
});

it('reproduces the succeeded generation from the docs', function () {
    $usage = [
        'input_text_tokens' => 12,
        'input_image_tokens' => 765,
        'output_tokens' => 6_450,
        'reasoning_tokens' => 3_184,
        'total_tokens' => 10_411,
    ];

    $cost = TokenPricer::cost($usage, RATES);

    // 60,000 + 7,650,000 + 258,000,000 + 39,800,000 nanodollars
    $this->assertSame(305_510_000, $cost->toInt());
    $this->assertSame('0.305510000', $cost->toUsdString(9));
});

it('reports a per type breakdown', function () {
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
    ], TokenPricer::breakdown($usage, RATES));
});

it('treats missing usage or rates as free', function () {
    $this->assertSame(0, TokenPricer::totalNanodollars([], []));
    $this->assertSame(
        258_000_000,
        TokenPricer::totalNanodollars(['output_tokens' => 6_450], RATES),
    );
    $this->assertSame(
        0,
        TokenPricer::totalNanodollars(['output_tokens' => 6_450], []),
    );
});

it('accepts numeric token counts and int rates', function () {
    $this->assertSame(575_000, TokenPricer::totalNanodollars(
        ['input_text_tokens' => '115'],
        ['input_text_tokens' => 5],
    ));
});

it('truncates below one nanodollar instead of drifting', function () {
    // 1 token at $0.0001 per 1M = 0.1 nanodollars.
    $this->assertSame(0, TokenPricer::costNanodollars(1, '0.0001'));
    // 11 tokens at $0.0001 per 1M = 1.1 nanodollars.
    $this->assertSame(1, TokenPricer::costNanodollars(11, '0.0001'));
});

it('returns a nan money value object', function () {
    $cost = TokenPricer::cost(['output_tokens' => 6_450], RATES);

    $this->assertInstanceOf(NanoMoney::class, $cost);
    $this->assertSame(258_000_000, $cost->toInt());
});

it('the four token types are the ones the provider bills', function () {
    $this->assertSame([
        'input_text_tokens',
        'input_image_tokens',
        'output_tokens',
        'reasoning_tokens',
    ], TokenPricer::TOKEN_TYPES);
});
