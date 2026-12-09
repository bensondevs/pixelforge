<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\DataTransferObjects\Webhooks;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation;
use PromptEdit\Pixelforge\Enums\PixelforgeEventType;

/**
 * One webhook delivery, read once so the ingest path never touches raw arrays.
 *
 * Pixelforge delivers events at least once, in any order, and warns that a terminal event
 * can arrive before the create request has even returned - so the two things a handler
 * needs are the provider generation id (to find or create the row) and the uuid we echoed
 * back inside `metadata` (to find it without racing that arrival). Both come out of here
 * instead of being dug out of the payload in three places.
 *
 * The event type is taken from the `Pixelforge-Event-Type` header when it is supplied,
 * because that is the value the provider treats as authoritative for routing. The header
 * is routed on, never hashed over: a signature covers the raw body and its timestamp.
 */
final readonly class Event
{
    private function __construct(
        public string $id,
        public ?PixelforgeEventType $type,
        public ?CarbonImmutable $createdAt,
        public ?Generation $generation,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(array $payload, ?string $typeHeader = null): self
    {
        $id = $payload['id'] ?? null;

        if (! is_string($id) || blank($id)) {
            throw new InvalidArgumentException('A Pixelforge event payload is missing its id.');
        }

        $bodyType = PixelforgeEventType::tryFromProvider(
            is_string($payload['type'] ?? null) ? $payload['type'] : null,
        );

        return new self(
            id: $id,
            type: PixelforgeEventType::tryFromProvider($typeHeader) ?? $bodyType,
            createdAt: self::timestamp($payload['created_at'] ?? null),
            generation: self::generation($payload),
        );
    }

    public function isPing(): bool
    {
        return $this->type?->is(PixelforgeEventType::Ping) ?? false;
    }

    /**
     * Does this event settle the generation? Falls back to the object's own status when
     * the header was absent, which is the only case worth guessing about.
     */
    public function isTerminal(): bool
    {
        return $this->type?->isTerminal() ?? $this->generation?->isTerminal() ?? false;
    }

    public function providerGenerationId(): ?string
    {
        return $this->generation?->id;
    }

    /**
     * The uuid we sent in `metadata` when the generation was submitted.
     */
    public function appGenerationUuid(): ?string
    {
        $uuid = $this->generation?->metadata['app_generation_uuid'] ?? null;

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function generation(array $payload): ?Generation
    {
        $object = $payload['data']['object'] ?? null;

        if (! is_array($object) || ! isset($object['id'], $object['status'])) {
            return null;
        }

        return Generation::fromResponse($object);
    }

    private static function timestamp(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }
}
