<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Observers;

use PromptEdit\Generations\Support\GenerationStateRecorder;
use PromptEdit\Pixelforge\Contracts\ObservesTerminalGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation as PixelforgeGeneration;

/**
 * Pixelforge's account of a finished generation, taken seriously even when nobody asked.
 *
 * The gateway calls this from its own wait loop with the generation object it just read - the one piece
 * of evidence that is available on every path, including the ones where the HTTP body turned out to be a
 * PNG. Settling behind this seam rather than inside the gateway is what lets a generation that finished
 * while the app was looking away be billed exactly once: the wait loop, a webhook delivery and the stale
 * sync all end up in the same writer with the same guard.
 *
 * It owns no rules of its own. Which row this generation is about, whether the row may move, and what
 * the move costs are all decided further down, because a seam that could disagree with the action behind
 * it would be a second source of truth about money.
 */
final readonly class SettleTerminalGeneration implements ObservesTerminalGeneration
{
    public function __construct(private GenerationStateRecorder $recorder) {}

    public function observe(PixelforgeGeneration $generation): void
    {
        $this->recorder->fromAccepted($generation);
    }
}
