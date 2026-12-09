<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions\Transport;

use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;
use PromptEdit\Pixelforge\Exceptions\ProviderException;
use Throwable;

/**
 * Pixelforge failed in a way this module has no case for.
 *
 * The default bucket, so an undocumented status, a proxy's html error page or a code added after
 * this release all land here instead of being guessed at. The raw body travels truncated because a
 * gateway timeout from an edge proxy is a different diagnosis from a provider 500, and by the time
 * anyone reads the log the response is gone.
 */
final class RequestFailed extends ProviderException
{
    /**
     * How much of the body is worth keeping in an exception message and a log line.
     */
    public const SNIPPET_LENGTH = 500;

    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        ?PixelforgeErrorCode $errorCode = null,
        ?string $providerMessage = null,
        private readonly ?string $bodySnippet = null,
    ) {
        parent::__construct($message, $code, $previous, $errorCode, $providerMessage);
    }

    /**
     * The beginning of the body as it arrived, or null if there was no body at all.
     */
    public function bodySnippet(): ?string
    {
        return $this->bodySnippet;
    }
}
