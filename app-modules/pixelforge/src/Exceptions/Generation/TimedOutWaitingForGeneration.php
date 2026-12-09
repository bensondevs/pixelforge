<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions\Generation;

use PromptEdit\Pixelforge\Contracts\ProvidesRetryAfterSeconds;
use PromptEdit\Pixelforge\Enums\PixelforgeGenerationStatus;
use PromptEdit\Pixelforge\Exceptions\ProviderException;

/**
 * The wait ran out while the generation was still running.
 *
 * Nothing failed: the provider is still working, still charging, and will still post the finished
 * picture. So the SDK's timeout is the wrong shape here - it would read as "this attempt is over" -
 * and a failover would be worse, because resubmitting the prompt buys a second image the user has
 * already paid for. What this exception asserts is that *local* patience expired and the answer is
 * somewhere else: the webhook, or the poller Phase 3 adds, keyed by the generation id it carries.
 */
final class TimedOutWaitingForGeneration extends ProviderException implements ProvidesRetryAfterSeconds
{
    private function __construct(
        string $message,
        private readonly string $providerGenerationId,
    ) {
        parent::__construct($message);
    }

    public static function waiting(
        string $providerGenerationId,
        int $seconds,
        PixelforgeGenerationStatus $status,
    ): self {
        return new self(
            message: "Pixelforge generation [{$providerGenerationId}] was still [{$status->value}] after {$seconds}s of waiting."
                . ' The provider may still finish it; resolve the terminal state from the webhook or a later poll.',
            providerGenerationId: $providerGenerationId,
        );
    }

    public function providerGenerationId(): string
    {
        return $this->providerGenerationId;
    }

    /**
     * No provider-side hint exists for this one - the generation has no eta - so a caller waits by
     * its own backoff policy instead of a number invented here.
     */
    public function retryAfterSeconds(): ?int
    {
        return null;
    }
}
