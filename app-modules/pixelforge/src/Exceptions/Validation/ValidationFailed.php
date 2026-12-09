<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions\Validation;

use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;
use PromptEdit\Pixelforge\Exceptions\ProviderException;
use Throwable;

/**
 * Pixelforge did not accept the request as written.
 *
 * The two extra fields are the whole reason this class exists: `param` names the offending
 * argument and `errors` lists what is wrong with it. A 422 with neither is a bug in this module -
 * we sent a body the documentation does not describe - and being able to print the parameter the
 * provider disliked is the difference between a two-minute fix and a guessing game against a
 * production key.
 *
 * Not failoverable by design: another provider would reject the same payload.
 */
class ValidationFailed extends ProviderException
{
    /**
     * @param  list<array<string, mixed>>  $errors
     */
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        ?PixelforgeErrorCode $errorCode = null,
        ?string $providerMessage = null,
        private readonly ?string $param = null,
        private readonly array $errors = [],
    ) {
        parent::__construct($message, $code, $previous, $errorCode, $providerMessage);
    }

    /**
     * The argument Pixelforge singled out, if it named one.
     */
    public function param(): ?string
    {
        return $this->param;
    }

    /**
     * The provider's per-field complaints, stored as sent.
     *
     * @return list<array<string, mixed>>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
