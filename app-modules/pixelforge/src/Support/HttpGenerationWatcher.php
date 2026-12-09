<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support;

use PromptEdit\Pixelforge\Contracts\WatchesProviderGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeWatchedGeneration;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;

/**
 * Asks the api what a generation looks like right now.
 *
 * This is the default watcher because polling is the only way to learn the truth when no webhook
 * has arrived yet, and it is deliberately thin: one GET, the object it returned, the response it
 * came in. Everything smarter than that - caching a delivery, refusing to look before a backoff
 * elapses - belongs to whoever binds a different implementation, not to the transport.
 */
final class HttpGenerationWatcher implements WatchesProviderGeneration
{
    public function __construct(private readonly GenerationsHttpClient $generations) {}

    public function terminalState(string $providerGenerationId): PixelforgeWatchedGeneration
    {
        return new PixelforgeWatchedGeneration(
            generation: $this->generations->retrieve($providerGenerationId),
            response: $this->generations->lastResponse(),
        );
    }
}
