<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\DataTransferObjects;

use Illuminate\Http\Client\Response;

/**
 * What one look at a generation produced: the object, and the response it was parsed from.
 *
 * The DTO is the part every consumer needs, but a wrapper exists for one reason - the AI SDK
 * exposes the raw HTTP response on every response object (`$response->raw`), and the only way to
 * hand it on is to keep it next to the parsed generation while the wait loop still remembers it.
 * It is nullable rather than required because a watcher that answers from a stored webhook
 * delivery has no response to show, and `null` is the truthful answer in that case.
 */
final readonly class PixelforgeWatchedGeneration
{
    public function __construct(
        public PixelforgeGeneration $generation,
        public ?Response $response = null,
    ) {}

    public function isTerminal(): bool
    {
        return $this->generation->isTerminal();
    }
}
