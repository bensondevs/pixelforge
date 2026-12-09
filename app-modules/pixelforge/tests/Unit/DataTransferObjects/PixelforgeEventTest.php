<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\DataTransferObjects;

use InvalidArgumentException;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeEvent;
use PromptEdit\Pixelforge\Enums\PixelforgeEventType;
use PromptEdit\Pixelforge\Enums\PixelforgeGenerationStatus;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;

/**
 * A webhook body, read once so nothing downstream digs into raw arrays.
 *
 * Events are delivered at least once, in any order, and can arrive before the create
 * request has returned - so the DTO exposes the two things the ingest path needs to find our
 * row (the provider generation id and the uuid we echoed back in metadata) without repeating
 * the payload spelunking in three places.
 */
it('reads a lifecycle event and its generation', function () {
    $event = PixelforgeEvent::fromPayload(PixelforgeFixture::payload('event_succeeded'));

    expect($event->id)->toBe('evt_01JC2Z9B7K2M4P6R8T0V3X5Z7A')
        ->and($event->type)->toBe(PixelforgeEventType::Succeeded)
        ->and($event->isTerminal())->toBeTrue()
        ->and($event->generation?->status)->toBe(PixelforgeGenerationStatus::Succeeded)
        ->and($event->providerGenerationId())->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($event->appGenerationUuid())->toBe('7d0e4b3c-5a1f-4e2b-9c8d-1a2b3c4d5e6f')
        ->and($event->createdAt?->format('Y-m-d H:i:s'))->toBe('2026-11-04 14:03:29');
});

it('carries no generation at all for a ping', function () {
    $event = PixelforgeEvent::fromPayload(PixelforgeFixture::payload('event_ping'));

    expect($event->type)->toBe(PixelforgeEventType::Ping)
        ->and($event->isPing())->toBeTrue()
        ->and($event->generation)->toBeNull()
        ->and($event->providerGenerationId())->toBeNull()
        ->and($event->appGenerationUuid())->toBeNull();
});

it('prefers the type from the header when the body is ambiguous', function () {
    $event = PixelforgeEvent::fromPayload(PixelforgeFixture::payload('event_processing'), 'generation.processing');

    expect($event->type)->toBe(PixelforgeEventType::Processing)
        ->and($event->isTerminal())->toBeFalse();
});

it('is not an event without an id', function () {
    expect(fn () => PixelforgeEvent::fromPayload(['object' => 'event', 'type' => 'ping']))
        ->toThrow(InvalidArgumentException::class);
});
