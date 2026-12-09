<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Contracts;

use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeWatchedGeneration;

/**
 * One look at a generation the provider is still working on.
 *
 * The name says what the caller wants - the state that ends the wait - while a single call is
 * allowed to answer "not yet": it is the gateway's deadline, not this method, that decides when
 * waiting stops. Keeping the question behind an interface is what lets Phase 3 bind a watcher
 * that answers from a webhook delivery it has already stored and skips the request entirely,
 * without the submit-and-wait loop changing a line.
 */
interface WatchesProviderGeneration
{
    /**
     * The generation's current state, plus the HTTP response it came from when there was one.
     */
    public function terminalState(string $providerGenerationId): PixelforgeWatchedGeneration;
}
