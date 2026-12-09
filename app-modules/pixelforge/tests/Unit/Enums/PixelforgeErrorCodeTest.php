<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\Enums;

use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;

/**
 * The whole error table from the API reference, encoded once.
 *
 * Pixelforge documents the code, its type group and the HTTP status for each failure, plus
 * the `Retry-After` it sends for the transient ones. Holding that table in an enum means
 * the exception mapper is a lookup rather than a pile of magic strings, and a new provider
 * code shows up as an unhandled case instead of a silently mis-classified retry - which,
 * against a billing API, is the difference between a wait and a second charge.
 */
dataset('http statuses', [
    ['invalid_api_key', 401],
    ['validation_failed', 422],
    ['content_policy_violation', 400],
    ['not_found', 404],
    ['idempotency_key_reused', 409],
    ['rate_limit_exceeded', 429],
    ['concurrency_limit_exceeded', 429],
    ['daily_limit_exceeded', 429],
    ['overloaded', 503],
    ['date_range_too_long', 422],
]);

it('carries every code the documentation lists', function () {
    expect(PixelforgeErrorCode::values())->toBe([
        'invalid_api_key',
        'validation_failed',
        'content_policy_violation',
        'not_found',
        'idempotency_key_reused',
        'rate_limit_exceeded',
        'concurrency_limit_exceeded',
        'daily_limit_exceeded',
        'overloaded',
        'date_range_too_long',
        'generation_failed',
        'internal_error',
    ]);
});

it('pairs each code with its documented http status', function (string $code, int $status) {
    expect(PixelforgeErrorCode::from($code)->httpStatus())->toBe($status);
})->with('http statuses');

it('gives the in object failure codes no http status of their own', function () {
    expect(PixelforgeErrorCode::GenerationFailed->httpStatus())->toBeNull()
        ->and(PixelforgeErrorCode::InternalError->httpStatus())->toBeNull();
});

it('only considers the rate limits and the overload worth retrying', function () {
    expect(PixelforgeErrorCode::RateLimitExceeded->isRetryable())->toBeTrue()
        ->and(PixelforgeErrorCode::ConcurrencyLimitExceeded->isRetryable())->toBeTrue()
        ->and(PixelforgeErrorCode::DailyLimitExceeded->isRetryable())->toBeTrue()
        ->and(PixelforgeErrorCode::Overloaded->isRetryable())->toBeTrue();

    $retryable = [
        PixelforgeErrorCode::RateLimitExceeded,
        PixelforgeErrorCode::ConcurrencyLimitExceeded,
        PixelforgeErrorCode::DailyLimitExceeded,
        PixelforgeErrorCode::Overloaded,
    ];

    foreach (PixelforgeErrorCode::cases() as $code) {
        if (! in_array($code, $retryable, true)) {
            expect($code->isRetryable())->toBeFalse("{$code->value} should not be retryable");
        }
    }
});

it('knows the retry after the docs state for the transient codes', function () {
    // "Too many generations queued or processing. Retry-After: 5." and
    // "Pixelforge is temporarily overloaded. Retry-After: 2."
    expect(PixelforgeErrorCode::ConcurrencyLimitExceeded->defaultRetryAfterSeconds())->toBe(5)
        ->and(PixelforgeErrorCode::Overloaded->defaultRetryAfterSeconds())->toBe(2);

    // The rest rely on the header being present, so there is no sane default.
    expect(PixelforgeErrorCode::RateLimitExceeded->defaultRetryAfterSeconds())->toBeNull()
        ->and(PixelforgeErrorCode::NotFound->defaultRetryAfterSeconds())->toBeNull();
});

it('leaves an unlisted code null rather than turning it into something else', function () {
    expect(PixelforgeErrorCode::tryFromProvider('model_is_on_holiday'))->toBeNull();
});

it('labels itself for the admin report', function () {
    expect(PixelforgeErrorCode::ConcurrencyLimitExceeded->label())->toBe('Concurrency limit exceeded')
        ->and(PixelforgeErrorCode::ContentPolicyViolation->label())->toBe('Content policy violation');
});
