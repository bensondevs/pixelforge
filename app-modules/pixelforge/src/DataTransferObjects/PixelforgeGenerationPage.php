<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\DataTransferObjects;

use InvalidArgumentException;

/**
 * One page of GET /v1/generations.
 *
 * The cursor is opaque and has to travel back to the provider untouched, so it is kept as the
 * string it is rather than being decoded or reordered. `has_more` defaults to false on purpose: an
 * endpoint that stops sending it should end the walk, since inventing a cursor would loop over the
 * same page forever and bill nothing while doing it.
 */
final readonly class PixelforgeGenerationPage
{
    /**
     * @param  list<PixelforgeGeneration>  $data
     */
    public function __construct(
        public array $data,
        public bool $hasMore,
        public ?string $nextCursor,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(array $payload): self
    {
        $rows = $payload['data'] ?? null;

        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new InvalidArgumentException(
                'A Pixelforge list payload carries no array of generations under data.',
            );
        }

        return new self(
            data: array_map(
                static fn (mixed $row): PixelforgeGeneration => is_array($row)
                    ? PixelforgeGeneration::fromResponse($row)
                    : throw new InvalidArgumentException('A Pixelforge list payload carries a non-object generation.'),
                $rows,
            ),
            hasMore: (bool) ($payload['has_more'] ?? false),
            nextCursor: isset($payload['next_cursor']) && is_string($payload['next_cursor'])
                ? $payload['next_cursor']
                : null,
        );
    }

    public function isEmpty(): bool
    {
        return blank($this->data);
    }

    public function isLastPage(): bool
    {
        return ! $this->hasMore;
    }
}
