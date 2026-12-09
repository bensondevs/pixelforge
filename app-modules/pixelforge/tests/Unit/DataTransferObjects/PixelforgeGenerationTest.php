<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\DataTransferObjects;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeGeneration;
use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;
use PromptEdit\Pixelforge\Enums\PixelforgeGenerationStatus;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;

/**
 * The generation object is the provider's whole story in one payload, and the money side of
 * the application reads it three ways: what happened (status), what it cost (usage x rates)
 * and when (the three timestamps).
 *
 * Every expectation is worked out from the documented example - the succeeded object's
 * 12 / 765 / 6,450 / 3,184 tokens at 5 / 10 / 40 / 12.50 USD per 1M are 60,000 + 7,650,000 +
 * 258,000,000 + 39,800,000 nanodollars. If the provider ever ships a payload this class
 * cannot read, the fixture round-trip is what says so.
 */
it('reads a queued generation without inventing anything', function () {
    $generation = PixelforgeGeneration::fromResponse(PixelforgeFixture::payload('generation_queued'));

    expect($generation->id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($generation->status)->toBe(PixelforgeGenerationStatus::Queued)
        ->and($generation->size)->toBe('1536x1024')
        ->and($generation->quality)->toBe('high')
        ->and($generation->referenceImages)->toBe(['https://example.com/style.png'])
        ->and($generation->metadata)->toBe(['order_id' => '1042'])
        ->and($generation->imageUrl)->toBeNull()
        ->and($generation->imageUrlExpiresAt)->toBeNull()
        ->and($generation->usage)->toBeNull()
        ->and($generation->error)->toBeNull()
        ->and($generation->isTerminal())->toBeFalse()
        ->and($generation->startedAt)->toBeNull()
        ->and($generation->completedAt)->toBeNull()
        ->and($generation->createdAt?->format('Y-m-d H:i:s'))->toBe('2026-11-04 14:03:11');
});

it('prices a succeeded generation from its own stored rates', function () {
    $generation = PixelforgeGeneration::fromResponse(PixelforgeFixture::payload('generation_succeeded'));

    expect($generation->isTerminal())->toBeTrue()
        ->and($generation->succeeded())->toBeTrue()
        ->and($generation->imageUrl)->not->toBeNull()
        ->and($generation->imageUrlExpiresAt)->toBeInstanceOf(CarbonImmutable::class);

    // 12 x 5.00 + 765 x 10.00 + 6450 x 40.00 + 3184 x 12.50, per 1M tokens.
    expect($generation->cost()->toInt())->toBe(305_510_000)
        ->and($generation->cost()->toUsdString(9))->toBe('0.305510000');
});

it('carries the error of a failed generation and costs nothing', function () {
    $generation = PixelforgeGeneration::fromResponse(PixelforgeFixture::payload('generation_failed'));

    expect($generation->failed())->toBeTrue()
        ->and($generation->error?->toEnum())->toBe(PixelforgeErrorCode::InternalError)
        ->and($generation->error?->message)->toContain('You were not charged')
        ->and($generation->cost()->isZero())->toBeTrue();
});

it('unwraps the generation from a webhook event', function () {
    $generation = PixelforgeGeneration::fromEvent(PixelforgeFixture::payload('event_succeeded'));

    expect($generation->id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($generation->status)->toBe(PixelforgeGenerationStatus::Succeeded)
        ->and($generation->metadata['app_generation_uuid'])->toBe('7d0e4b3c-5a1f-4e2b-9c8d-1a2b3c4d5e6f');
});

it('writes back the payload it read', function (string $fixture) {
    $payload = PixelforgeFixture::payload($fixture);

    expect(PixelforgeGeneration::fromResponse($payload)->toResponseArray())->toEqual($payload);
})->with(['generation_queued', 'generation_succeeded', 'generation_failed']);

it('refuses a payload it could never bill', function () {
    expect(fn () => PixelforgeGeneration::fromResponse([
        'id' => 'gen_1',
        'object' => 'generation',
        'status' => 'succeeded',
        // no rates: the cost would silently become zero
    ]))->toThrow(InvalidArgumentException::class);
});

it('refuses a status the documentation does not list', function () {
    expect(fn () => PixelforgeGeneration::fromResponse([
        'id' => 'gen_1',
        'object' => 'generation',
        'status' => 'cancelling',
        'rates' => ['output_tokens' => '40.00'],
    ]))->toThrow(InvalidArgumentException::class);
});

it('compares its cost with the money object the rest of the app uses', function () {
    $generation = PixelforgeGeneration::fromResponse(PixelforgeFixture::payload('generation_succeeded'));

    expect($generation->cost()->equals(NanoMoney::fromUsdString('0.305510000')))->toBeTrue();
});
