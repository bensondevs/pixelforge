<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support\Watching;

use PromptEdit\Pixelforge\Contracts\ObservesTerminalGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation;

/**
 * The Phase 2 settlement seam: it exists, and it does nothing.
 *
 * The provider has already done the accounting by the time a generation reaches a terminal state;
 * what is missing is the local half - the `generations` row and the wallet movement Phase 3 adds.
 * Until then the honest default is a listener that drops the object rather than one that pretends
 * to record it. Binding the real implementation is a one-line container change, which is the whole
 * reason the gateway asks an interface instead of calling something concrete.
 */
final class NullTerminalGenerationObserver implements ObservesTerminalGeneration
{
    public function observe(Generation $generation): void
    {
        //
    }
}
