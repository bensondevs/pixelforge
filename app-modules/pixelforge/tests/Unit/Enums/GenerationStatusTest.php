<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\Enums;

use InvalidArgumentException;
use PromptEdit\Pixelforge\Enums\GenerationStatus;

/**
 * The provider's four lifecycle states, named the way the API names them.
 *
 * Pixelforge documents `queued -> processing -> succeeded|failed` with the last two final,
 * and warns that webhooks can arrive out of order. The distinction between "still moving"
 * and "never changes again" is therefore the single most load-bearing fact about a
 * generation, so it lives on the enum instead of being re-derived at each call site.
 */
it('uses the documented wire values', function () {
    expect(GenerationStatus::values())
        ->toBe(['queued', 'processing', 'succeeded', 'failed']);
});

it('only treats the last two states as terminal', function () {
    expect(GenerationStatus::Queued->isTerminal())->toBeFalse()
        ->and(GenerationStatus::Processing->isTerminal())->toBeFalse()
        ->and(GenerationStatus::Succeeded->isTerminal())->toBeTrue()
        ->and(GenerationStatus::Failed->isTerminal())->toBeTrue();
});

it('something still running is the same thing as not terminal', function () {
    expect(GenerationStatus::Queued->isInProgress())->toBeTrue()
        ->and(GenerationStatus::Failed->isInProgress())->toBeFalse();
});

it('bills a succeeded generation and nothing for a failed one', function () {
    expect(GenerationStatus::Succeeded->isBillable())->toBeTrue()
        ->and(GenerationStatus::Failed->isBillable())->toBeFalse();
});

it('reads the provider string back into the enum', function () {
    expect(GenerationStatus::fromProvider('processing'))
        ->toBe(GenerationStatus::Processing);
});

it('treats an unknown provider status as a bug rather than a default', function () {
    expect(GenerationStatus::tryFromProvider('cancelling'))->toBeNull();

    expect(fn () => GenerationStatus::fromProvider('cancelling'))
        ->toThrow(InvalidArgumentException::class);
});

it('labels itself for the history ui', function () {
    expect(GenerationStatus::Succeeded->label())->toBe('Succeeded')
        ->and(GenerationStatus::Queued->label())->toBe('Queued');
});
