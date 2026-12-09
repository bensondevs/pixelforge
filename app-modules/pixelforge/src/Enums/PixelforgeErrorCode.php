<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;

/**
 * Every error code the Pixelforge API reference documents, with its HTTP status.
 *
 * The provider splits failures into an `error.type` group and a machine-readable
 * `error.code`, and the code is the only part that is stable across releases: the
 * message is written for humans and the type is coarse. Holding the code -> status ->
 * retry decision here means the exception mapper is a lookup table, so a new provider
 * code surfaces as an unhandled case in tests instead of being silently mis-classified
 * as something worth retrying - which, against a billing API, means a duplicate charge.
 *
 * The last two cases never appear in an error response: they are the `error.code`
 * values inside a failed generation object, where there is no HTTP status at all.
 */
enum PixelforgeErrorCode: string
{
    use EnumExtension;

    case InvalidApiKey = 'invalid_api_key';

    case ValidationFailed = 'validation_failed';

    case ContentPolicyViolation = 'content_policy_violation';

    case NotFound = 'not_found';

    case IdempotencyKeyReused = 'idempotency_key_reused';

    case RateLimitExceeded = 'rate_limit_exceeded';

    case ConcurrencyLimitExceeded = 'concurrency_limit_exceeded';

    case DailyLimitExceeded = 'daily_limit_exceeded';

    case Overloaded = 'overloaded';

    case DateRangeTooLong = 'date_range_too_long';

    case GenerationFailed = 'generation_failed';

    case InternalError = 'internal_error';

    /**
     * The status the documentation pairs with this code, or null for the two codes
     * that only ever travel inside a generation object.
     */
    public function httpStatus(): ?int
    {
        return match ($this) {
            self::InvalidApiKey => 401,
            self::ContentPolicyViolation => 400,
            self::NotFound => 404,
            self::IdempotencyKeyReused => 409,
            self::RateLimitExceeded, self::ConcurrencyLimitExceeded, self::DailyLimitExceeded => 429,
            self::Overloaded => 503,
            self::ValidationFailed, self::DateRangeTooLong => 422,
            self::GenerationFailed, self::InternalError => null,
        };
    }

    /**
     * Would submitting again later plausibly work?
     *
     * Only the throttling and overload codes: everything else is a bad request, a
     * bad key or a policy decision, and retrying those wastes queue slots and, for
     * an idempotency conflict, risks a second charge.
     */
    public function isRetryable(): bool
    {
        return $this->isIn([
            self::RateLimitExceeded,
            self::ConcurrencyLimitExceeded,
            self::DailyLimitExceeded,
            self::Overloaded,
        ]);
    }

    /**
     * The `Retry-After` the docs state for this code when the header is missing.
     *
     * Null means there is no documented number - the provider sends a header with a
     * real value, so a caller that needs one has to read it rather than invent it.
     */
    public function defaultRetryAfterSeconds(): ?int
    {
        return match ($this) {
            self::ConcurrencyLimitExceeded => 5,
            self::Overloaded => 2,
            default => null,
        };
    }

    public static function tryFromProvider(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }

    public function label(): string
    {
        return match ($this) {
            self::InvalidApiKey => 'Invalid API key',
            self::ValidationFailed => 'Validation failed',
            self::ContentPolicyViolation => 'Content policy violation',
            self::NotFound => 'Not found',
            self::IdempotencyKeyReused => 'Idempotency key reused',
            self::RateLimitExceeded => 'Rate limit exceeded',
            self::ConcurrencyLimitExceeded => 'Concurrency limit exceeded',
            self::DailyLimitExceeded => 'Daily limit exceeded',
            self::Overloaded => 'Provider overloaded',
            self::DateRangeTooLong => 'Date range too long',
            self::GenerationFailed => 'Generation failed',
            self::InternalError => 'Internal error',
        };
    }
}
