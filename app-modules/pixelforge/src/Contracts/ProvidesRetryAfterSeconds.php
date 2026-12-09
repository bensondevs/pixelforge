<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Contracts;

/**
 * An exception that knows how long the provider asked us to wait.
 *
 * The AI SDK's failover vocabulary says "try another provider", which is the wrong answer for
 * Pixelforge: a throttle is per api key, so another agent on the same key would be throttled too.
 * Phase 3's job therefore catches this interface instead of the two classes that implement it, and
 * sleeps for the documented interval rather than failing over.
 *
 * A null is a real answer, not a missing one - it means Pixelforge gave no number and the caller's
 * own backoff applies.
 */
interface ProvidesRetryAfterSeconds
{
    public function retryAfterSeconds(): ?int;
}
