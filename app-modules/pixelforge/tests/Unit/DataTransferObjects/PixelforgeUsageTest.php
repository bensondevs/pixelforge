<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\DataTransferObjects;

use Laravel\Ai\Responses\Data\ImageUsage;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeUsage;

/**
 * One set of token counts, two vocabularies.
 *
 * Billing must use the provider's four keys verbatim so a settled cost reconciles with
 * GET /v1/usage, while the AI SDK only understands input / output / reasoning buckets. This
 * DTO is the only place allowed to translate between them, which is what keeps pricing
 * independent of how the SDK happens to name its counters.
 */
const USAGE_PAYLOAD = [
    'input_text_tokens' => 12,
    'input_image_tokens' => 765,
    'output_tokens' => 6450,
    'reasoning_tokens' => 3184,
    'total_tokens' => 10411,
];

it('stays null while the generation is still running', function () {
    expect(PixelforgeUsage::fromArray(null))->toBeNull();
});

it('writes back the provider keys untouched', function () {
    $usage = PixelforgeUsage::fromArray(USAGE_PAYLOAD);

    expect($usage?->toArray())->toEqual(USAGE_PAYLOAD)
        ->and($usage?->inputTextTokens)->toBe(12)
        ->and($usage?->totalTokens)->toBe(10411);
});

it('folds missing counts into zeros instead of guessing', function () {
    $usage = PixelforgeUsage::fromArray(['output_tokens' => 42]);

    expect($usage?->outputTokens)->toBe(42)
        ->and($usage?->inputTextTokens)->toBe(0)
        ->and($usage?->inputImageTokens)->toBe(0)
        ->and($usage?->reasoningTokens)->toBe(0);
});

it('maps the provider counts onto the sdk buckets', function () {
    $usage = PixelforgeUsage::fromArray(USAGE_PAYLOAD)?->toImageUsage();

    expect($usage)->toBeInstanceOf(ImageUsage::class)
        // Input is text plus image, exactly as the SDK defines inputTokens.
        ->and($usage?->inputTokens)->toBe(777)
        ->and($usage?->outputTokens)->toBe(6450)
        ->and($usage?->reasoningTokens)->toBe(3184)
        ->and($usage?->imageInputTokens)->toBe(765);
});
