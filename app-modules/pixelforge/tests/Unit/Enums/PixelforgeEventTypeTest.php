<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\Enums;

use InvalidArgumentException;
use PromptEdit\Pixelforge\Enums\PixelforgeEventType;

/**
 * The four events Pixelforge posts, using its dotted wire names.
 *
 * `ping` is the odd one out: it carries no generation and must be acknowledged without
 * touching any state, so the enum has to be able to tell it apart from the three lifecycle
 * events. An event type the documentation does not list has to surface as one, too - a
 * silently ignored `generation.cancelled` would leave a generation stuck forever.
 */
it('matches the documented event names', function () {
    expect(PixelforgeEventType::values())->toBe([
        'generation.processing',
        'generation.succeeded',
        'generation.failed',
        'ping',
    ]);
});

it('knows that a ping carries no generation', function () {
    expect(PixelforgeEventType::Ping->describesGeneration())->toBeFalse()
        ->and(PixelforgeEventType::Succeeded->describesGeneration())->toBeTrue()
        ->and(PixelforgeEventType::Failed->describesGeneration())->toBeTrue();
});

it('marks the lifecycle events that end a generation', function () {
    expect(PixelforgeEventType::Succeeded->isTerminal())->toBeTrue()
        ->and(PixelforgeEventType::Failed->isTerminal())->toBeTrue()
        ->and(PixelforgeEventType::Processing->isTerminal())->toBeFalse()
        ->and(PixelforgeEventType::Ping->isTerminal())->toBeFalse();
});

it('reads the header value back into the enum', function () {
    expect(PixelforgeEventType::fromProvider('generation.succeeded'))
        ->toBe(PixelforgeEventType::Succeeded);
});

it('refuses an event type the documentation does not list', function () {
    expect(PixelforgeEventType::tryFromProvider('generation.cancelled'))->toBeNull();

    expect(fn () => PixelforgeEventType::fromProvider('generation.cancelled'))
        ->toThrow(InvalidArgumentException::class);
});

it('labels itself for the inbound event log', function () {
    expect(PixelforgeEventType::Succeeded->label())->toBe('Generation succeeded')
        ->and(PixelforgeEventType::Ping->label())->toBe('Ping');
});
