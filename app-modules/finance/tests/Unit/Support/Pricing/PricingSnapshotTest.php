<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Support\Pricing;

use InvalidArgumentException;
use PromptEdit\Finance\Support\Pricing\PricingSnapshot;
use PromptEdit\Finance\Tests\Support\PricingFixture;

/**
 * The snapshot is the only place the provider's pricing document enters the
 * application, so these tests read the payload exactly as GET /v1/pricing
 * returns it (tests/fixtures/pricing.json) and assert the numbers the docs print
 * alongside it. Nothing here touches HTTP: the transport lives behind
 * ProvidesPricingSnapshot.
 */
function pricingSnapshot(): PricingSnapshot
{
    return PricingFixture::snapshot();
}

it('reads the rates the docs publish', function () {
    $this->assertSame([
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ], pricingSnapshot()->rates);
});

it('reads the token counting rules', function () {
    $snapshot = pricingSnapshot();

    $this->assertSame(4, $snapshot->charactersPerTextToken);
    $this->assertSame(0.15, $snapshot->textTokenVariance);
    $this->assertSame(765, $snapshot->perReferenceImage);
});

it('holds the output token table by quality and size', function () {
    $snapshot = pricingSnapshot();

    $this->assertSame(6450, $snapshot->outputTokens('high', '1536x1024'));
    $this->assertSame(6450, $snapshot->outputTokens('high', '1024x1536'));
    $this->assertSame(4300, $snapshot->outputTokens('high', '1024x1024'));
    $this->assertSame(1650, $snapshot->outputTokens('medium', '1024x1536'));
    $this->assertSame(1100, $snapshot->outputTokens('medium', '1024x1024'));
    $this->assertSame(420, $snapshot->outputTokens('low', '1536x1024'));
    $this->assertSame(280, $snapshot->outputTokens('low', '1024x1024'));
});

it('holds the reasoning range per quality', function () {
    $this->assertSame(['min' => 0, 'max' => 500], pricingSnapshot()->reasoningBounds('low'));
    $this->assertSame(['min' => 200, 'max' => 2000], pricingSnapshot()->reasoningBounds('medium'));
    $this->assertSame(['min' => 1000, 'max' => 8000], pricingSnapshot()->reasoningBounds('high'));
});

it('estimates text tokens at one token per four characters', function () {
    $snapshot = pricingSnapshot();

    // The docs count Unicode characters, not bytes: 8 two-byte accents are
    // still 8 characters, so 2 tokens.
    $this->assertSame(100, $snapshot->estimatedTextTokens(400));
    $this->assertSame(2, $snapshot->estimatedTextTokens(mb_strlen('éééééééé')));
    $this->assertSame(1, $snapshot->estimatedTextTokens(1));
    $this->assertSame(1, $snapshot->estimatedTextTokens(4));
    $this->assertSame(2, $snapshot->estimatedTextTokens(5));
    $this->assertSame(0, $snapshot->estimatedTextTokens(0));
});

it('bounds text tokens within the documented variance', function () {
    $snapshot = pricingSnapshot();

    // 400 characters => 100 estimated, and the real count is within 15% either way.
    $this->assertSame(['min' => 85, 'max' => 115], $snapshot->textTokenBounds(400));
    // 100 characters => 25 estimated => 21.25 .. 28.75, floored and ceiled.
    $this->assertSame(['min' => 21, 'max' => 29], $snapshot->textTokenBounds(100));
    $this->assertSame(['min' => 0, 'max' => 0], $snapshot->textTokenBounds(0));
});

it('keeps token bounds exact for counts where floats would round wrong', function () {
    $snapshot = pricingSnapshot();

    // 80 characters is 20 estimated tokens, which is 17 at -15% and 23 at
    // +15% exactly. Float arithmetic on 0.85/1.15 lands either side of those
    // integers, so this is the regression guard for that.
    $this->assertSame(['min' => 17, 'max' => 23], $snapshot->textTokenBounds(80));
    // 68 characters is 17 tokens: 14.45 and 19.55, floored and ceiled.
    $this->assertSame(['min' => 14, 'max' => 20], $snapshot->textTokenBounds(68));
    // A one-token prompt can legitimately be billed as zero tokens.
    $this->assertSame(['min' => 0, 'max' => 2], $snapshot->textTokenBounds(4));
});

it('normalises the rates it was given', function () {
    $snapshot = PricingSnapshot::fromPayload([
        'rates' => ['output_tokens' => 40, 'input_text_tokens' => '5.00'],
        'tokens' => PricingFixture::payload()['tokens'],
    ]);

    $this->assertSame('40.00', $snapshot->rate('output_tokens'));
    $this->assertSame('5.00', $snapshot->rate('input_text_tokens'));
    $this->assertNull($snapshot->rate('reasoning_tokens'));
});

it('survives a round trip through its array form', function () {
    $snapshot = pricingSnapshot();
    $restored = PricingSnapshot::fromArray($snapshot->toArray());

    $this->assertSame($snapshot->toArray(), $restored->toArray());
    $this->assertSame(6450, $restored->outputTokens('high', '1536x1024'));
    $this->assertSame(['min' => 1000, 'max' => 8000], $restored->reasoningBounds('high'));
    $this->assertSame('12.50', $restored->rate('reasoning_tokens'));
});

it('refuses a payload without rates', function () {
    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/rates/');

    PricingSnapshot::fromPayload(['tokens' => PricingFixture::payload()['tokens']]);
});

it('refuses a payload that does not describe the usd per million unit', function () {
    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/per_1m_tokens/');

    PricingSnapshot::fromPayload([
        'unit' => 'per_token',
        'rates' => PricingFixture::payload()['rates'],
        'tokens' => PricingFixture::payload()['tokens'],
    ]);
});

it('reports when a combination is not in the table', function (string $quality, string $size) {
    $this->expectException(InvalidArgumentException::class);

    pricingSnapshot()->outputTokens($quality, $size);
})->with([
    'unknown size' => ['high', '2048x2048'],
    'unknown quality' => ['ultra', '1024x1024'],
]);

it('refuses a snapshot without a token table', function () {
    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/output token table/');

    PricingSnapshot::fromArray([
        'rates' => PricingFixture::payload()['rates'],
        'reasoning' => PricingFixture::payload()['tokens']['reasoning'],
    ]);
});

it('reports when a quality has no reasoning range', function () {
    $this->expectException(InvalidArgumentException::class);

    pricingSnapshot()->reasoningBounds('ultra');
});
