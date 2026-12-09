<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions;

use Laravel\Ai\Exceptions\AiException;
use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;
use Throwable;

/**
 * Base for the Pixelforge failures that are not the AI SDK's own.
 *
 * Extending `AiException` is what makes the SDK treat a domain refusal as an AI failure
 * worth recording on the `ImageFailed` event, and carrying the provider's code plus its
 * human message means a caller can branch on the code without re-reading the response.
 *
 * Nothing in here is failoverable: a retried request that Pixelforge refused for a reason
 * that will not change is wasted money. The retryable failures extend the SDK's
 * `RateLimitedException` / `ProviderOverloadedException` instead, so the only difference a
 * consumer has to know about is whether the exception implements `FailoverableException`.
 */
abstract class PixelforgeException extends AiException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?PixelforgeErrorCode $errorCode = null,
        private readonly ?string $providerMessage = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * The provider's machine-readable code, or null for a failure that never left the
     * application (a missing key, an unsupported attachment).
     */
    public function errorCode(): ?PixelforgeErrorCode
    {
        return $this->errorCode;
    }

    /**
     * The message Pixelforge wrote for humans, safe to show in an admin view but never to
     * branch on.
     */
    public function providerMessage(): ?string
    {
        return $this->providerMessage;
    }
}
