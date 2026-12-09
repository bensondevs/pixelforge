<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions\Generation;

use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation;
use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;
use PromptEdit\Pixelforge\Exceptions\ProviderException;

/**
 * Pixelforge accepted the request, ran it, and the picture never came out.
 *
 * This is not an HTTP error: the generation comes back through a 200, and the only trace of the
 * failure is its `error` block. Returning an empty `ImageResponse` instead would be worse than
 * misleading - `firstImage()` would raise a generic runtime error two frames away from the reason,
 * and the reason is the useful part: `internal_error` says the user was not charged and a retry is
 * worth it, while `content_policy_violation` says neither is.
 *
 * Not failoverable on purpose. Whether a second attempt is worth another hold on the wallet is a
 * decision about this prompt and this account, and it belongs to whoever queued the job.
 */
final class GenerationFailed extends ProviderException
{
    private function __construct(
        string $message,
        ?PixelforgeErrorCode $errorCode,
        ?string $providerMessage,
        private readonly string $providerGenerationId,
    ) {
        parent::__construct($message, 0, null, $errorCode, $providerMessage);
    }

    public static function fromGeneration(Generation $generation): self
    {
        $error = $generation->error;
        $code = $error?->toEnum();

        return new self(
            message: 'Pixelforge generation [' . $generation->id . '] failed'
                . ($code === null ? '' : ' [' . $code->value . ']')
                . ': ' . ($error->message ?? 'the provider gave no details.'),
            errorCode: $code,
            providerMessage: $error?->message,
            providerGenerationId: $generation->id,
        );
    }

    /**
     * The generation that was billed an attempt and produced nothing - the id a reconciliation has
     * to look for, since there is no response body left to read it from.
     */
    public function providerGenerationId(): string
    {
        return $this->providerGenerationId;
    }
}
