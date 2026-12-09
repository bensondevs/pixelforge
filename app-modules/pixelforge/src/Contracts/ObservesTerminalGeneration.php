<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Contracts;

use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeGeneration;

/**
 * The seam between "Pixelforge finished" and "the wallet was charged".
 *
 * The gateway hands over the generation object it just read from the provider - authoritative,
 * already priced, and available even when the HTTP response is a binary download or nothing at
 * all. Phase 3 binds the settlement here; until then the container resolves a null
 * implementation, which is the only honest statement a poll-only Phase 2 can make about money.
 *
 * It is called once per wait that reaches a terminal state, which means a retried job can deliver
 * the same generation twice: whoever settles behind this interface has to key on the generation id,
 * exactly as the webhook handler of Phase 3 will have to.
 */
interface ObservesTerminalGeneration
{
    public function observe(PixelforgeGeneration $generation): void;
}
