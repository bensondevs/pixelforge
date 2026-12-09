<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Exceptions;

use PromptEdit\Finance\Support\Money\CreditFormatter;
use RuntimeException;
use Throwable;

/**
 * Raised when a hold or capture would push the credit balance below zero.
 *
 * The form layer turns it into a validation error on the credits field, so the
 * numbers travel with the exception instead of being recomputed from the model.
 */
class InsufficientCredits extends RuntimeException
{
    public function __construct(
        public readonly int $requiredCents,
        public readonly int $availableCents,
        ?Throwable $previous = null,
    ) {
        parent::__construct(sprintf(
            'Not enough credits: %s required, %s available.',
            CreditFormatter::usd($requiredCents),
            CreditFormatter::usd($availableCents),
        ), 0, $previous);
    }

    /**
     * Message safe to show to the person who triggered the charge.
     */
    public function toValidationMessage(): string
    {
        return sprintf(
            'Your balance is %s, but this generation can cost up to %s. Top up your credits to continue.',
            CreditFormatter::usd($this->availableCents),
            CreditFormatter::usd($this->requiredCents),
        );
    }
}
