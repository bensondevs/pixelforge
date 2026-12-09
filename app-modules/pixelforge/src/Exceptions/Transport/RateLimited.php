<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions\Transport;

use Laravel\Ai\Exceptions\RateLimitedException;
use PromptEdit\Pixelforge\Contracts\ProvidesRetryAfterSeconds;
use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;
use Throwable;

/**
 * Pixelforge is throttling this key: rate, concurrency or daily quota.
 *
 * Extending the SDK's `RateLimitedException` is what makes the class failoverable, which is the
 * right call for an agent with several providers and the wrong call for a job with one - hence the
 * `Retry-After` riding along, so Phase 3 can wait instead of switching and paying twice. The three
 * documented codes share this class because the handling is identical; `errorCode()` says which.
 */
final class RateLimited extends RateLimitedException implements ProvidesRetryAfterSeconds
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
