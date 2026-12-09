<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\Enums;

use InvalidArgumentException;
use PromptEdit\Pixelforge\Enums\EventType;

/**
 * The four events Pixelforge posts, using its dotted wire names.
 *
 * `ping` is the odd one out: it carries no generation and must be acknowledged without
 * touching any state, so the enum has to be able to tell it apart from the three lifecycle
 * events. An event type the documentation does not list has to surface as one, too - a
 * silently ignored `generation.cancelled` would leave a generation stuck forever.
 */
it('matches the documented event names', function () {
    expect(EventType::values())->toBe([
        'generation.processing',
        'generation.succeeded',
        'generation.failed',
        'ping',
    ]);
});

it('knows that a ping carries no generation', function () {
    expect(EventType::Ping->describesGeneration())->toBeFalse()
        ->and(EventType::Succeeded->describesGeneration())->toBeTrue()
        ->and(EventType::Failed->describesGeneration())->toBeTrue();
});

it('marks the lifecycle events that end a generation', function () {
    expect(EventType::Succeeded->isTerminal())->toBeTrue()
        ->and(EventType::Failed->isTerminal())->toBeTrue()
        ->and(EventType::Processing->isTerminal())->toBeFalse()
        ->and(EventType::Ping->isTerminal())->toBeFalse();
});

it('reads the header value back into the enum', function () {
    expect(EventType::fromProvider('generation.succeeded'))
        ->toBe(EventType::Succeeded);
});

it('refuses an event type the documentation does not list', function () {
    expect(EventType::tryFromProvider('generation.cancelled'))->toBeNull();

    expect(fn () => EventType::fromProvider('generation.cancelled'))
        ->toThrow(InvalidArgumentException::class);
});

it('labels itself for the inbound event log', function () {
    expect(EventType::Succeeded->label())->toBe('Generation succeeded')
        ->and(EventType::Ping->label())->toBe('Ping');
});
