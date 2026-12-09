<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions;

use Laravel\Ai\Exceptions\ProviderOverloadedException;
use PromptEdit\Pixelforge\Contracts\ProvidesRetryAfterSeconds;
use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;
use Throwable;

/**
 * Pixelforge is up but has no capacity right now.
 *
 * The only mapped failure that is genuinely someone else's problem: nothing about the request was
 * wrong, so failing over to another provider is reasonable - but the documented two second
 * `Retry-After` is usually cheaper than a second wallet hold, which is why it rides along here too.
 */
final class PixelforgeOverloaded extends ProviderOverloadedException implements ProvidesRetryAfterSeconds
{
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?PixelforgeErrorCode $errorCode = null,
        private readonly ?string $providerMessage = null,
        private readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function errorCode(): ?PixelforgeErrorCode
    {
        return $this->errorCode;
    }

    public function providerMessage(): ?string
    {
        return $this->providerMessage;
    }

    public function retryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }
}
