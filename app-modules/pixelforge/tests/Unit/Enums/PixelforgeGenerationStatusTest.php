<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\Enums;

use InvalidArgumentException;
use PromptEdit\Pixelforge\Enums\PixelforgeGenerationStatus;

/**
 * The provider's four lifecycle states, named the way the API names them.
 *
 * Pixelforge documents `queued -> processing -> succeeded|failed` with the last two final,
 * and warns that webhooks can arrive out of order. The distinction between "still moving"
 * and "never changes again" is therefore the single most load-bearing fact about a
 * generation, so it lives on the enum instead of being re-derived at each call site.
 */
it('uses the documented wire values', function () {
    expect(PixelforgeGenerationStatus::values())
        ->toBe(['queued', 'processing', 'succeeded', 'failed']);
});

it('only treats the last two states as terminal', function () {
    expect(PixelforgeGenerationStatus::Queued->isTerminal())->toBeFalse()
        ->and(PixelforgeGenerationStatus::Processing->isTerminal())->toBeFalse()
        ->and(PixelforgeGenerationStatus::Succeeded->isTerminal())->toBeTrue()
        ->and(PixelforgeGenerationStatus::Failed->isTerminal())->toBeTrue();
});

it('something still running is the same thing as not terminal', function () {
    expect(PixelforgeGenerationStatus::Queued->isInProgress())->toBeTrue()
        ->and(PixelforgeGenerationStatus::Failed->isInProgress())->toBeFalse();
});

it('bills a succeeded generation and nothing for a failed one', function () {
    expect(PixelforgeGenerationStatus::Succeeded->isBillable())->toBeTrue()
        ->and(PixelforgeGenerationStatus::Failed->isBillable())->toBeFalse();
});

it('reads the provider string back into the enum', function () {
    expect(PixelforgeGenerationStatus::fromProvider('processing'))
        ->toBe(PixelforgeGenerationStatus::Processing);
});

it('treats an unknown provider status as a bug rather than a default', function () {
    expect(PixelforgeGenerationStatus::tryFromProvider('cancelling'))->toBeNull();

    expect(fn () => PixelforgeGenerationStatus::fromProvider('cancelling'))
        ->toThrow(InvalidArgumentException::class);
});

it('labels itself for the history ui', function () {
    expect(PixelforgeGenerationStatus::Succeeded->label())->toBe('Succeeded')
        ->and(PixelforgeGenerationStatus::Queued->label())->toBe('Queued');
});
