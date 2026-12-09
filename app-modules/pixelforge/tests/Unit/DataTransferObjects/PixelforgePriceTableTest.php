<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\DataTransferObjects;

use InvalidArgumentException;
use PromptEdit\Finance\Support\Pricing\PricingSnapshot;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgePriceTable;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;

/**
 * GET /v1/pricing, handed over as the value object the money module expects.
 *
 * The documentation warns that rates change, so nothing may hardcode them: this DTO is the
 * transport, and `toSnapshot()` is the single point where the provider's document becomes
 * PromptEdit's price list. It asserts the published tables digit for digit, including the
 * 6,450 output tokens the worked example bills.
 */
it('reads the document as published', function () {
    $table = PixelforgePriceTable::fromPayload(PixelforgeFixture::payload('pricing'));

    expect($table->currency)->toBe('usd')
        ->and($table->unit)->toBe('per_1m_tokens')
        ->and($table->rates)->toBe([
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ]);
});

it('hands the money module a snapshot it can price with', function () {
    $snapshot = PixelforgePriceTable::fromPayload(PixelforgeFixture::payload('pricing'))->toSnapshot();

    expect($snapshot)->toBeInstanceOf(PricingSnapshot::class)
        ->and($snapshot->outputTokens('high', '1536x1024'))->toBe(6450)
        ->and($snapshot->perReferenceImage)->toBe(765)
        ->and($snapshot->reasoningBounds('high'))->toBe(['min' => 1000, 'max' => 8000])
        ->and($snapshot->referenceImageTokens(2))->toBe(1530);
});

it('refuses a price list in another unit instead of misreading it', function () {
    $payload = PixelforgeFixture::payload('pricing');
    $payload['unit'] = 'per_1k_tokens';

    expect(fn () => PixelforgePriceTable::fromPayload($payload)->toSnapshot())
        ->toThrow(InvalidArgumentException::class);
});
