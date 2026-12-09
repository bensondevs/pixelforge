<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use PromptEdit\Pixelforge\Contracts\ProvidesRetryAfterSeconds;
use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;
use PromptEdit\Pixelforge\Exceptions\PixelforgeContentBlocked;
use PromptEdit\Pixelforge\Exceptions\PixelforgeDateRangeTooLong;
use PromptEdit\Pixelforge\Exceptions\PixelforgeException;
use PromptEdit\Pixelforge\Exceptions\PixelforgeIdempotencyReused;
use PromptEdit\Pixelforge\Exceptions\PixelforgeNotFound;
use PromptEdit\Pixelforge\Exceptions\PixelforgeOverloaded;
use PromptEdit\Pixelforge\Exceptions\PixelforgeRateLimited;
use PromptEdit\Pixelforge\Exceptions\PixelforgeRequestFailed;
use PromptEdit\Pixelforge\Exceptions\PixelforgeValidationFailed;
use PromptEdit\Pixelforge\Support\PixelforgeErrorParser;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use RuntimeException;

/**
 * What a caller is allowed to catch when a Pixelforge call fails.
 *
 * The provider's own vocabulary - `error.code` plus a status - is not something the rest of the
 * app should learn, because the AI SDK already has a failover protocol: an exception implementing
 * `FailoverableException` is worth another provider, and one that does not is a decision the user
 * has to be told about. This mapping is the only place the two vocabularies meet, so a mistake
 * here is either a wasted second charge (a refusal retried) or a dropped generation (a throttle
 * treated as final).
 *
 * The four payloads the API reference prints verbatim come from fixtures; the rest are synthesized
 * from the same envelope, because what is under test is the lookup and not the prose.
 */
function errorBody(string $code, string $type = 'api_error'): string
{
    return (string) json_encode([
        'error' => [
            'type' => $type,
            'code' => $code,
            'message' => 'Pixelforge said no [' . $code . '].',
        ],
    ], JSON_THROW_ON_ERROR);
}

function failedCall(string $body, int $status = 400, array $headers = []): RequestException
{
    return new RequestException(PixelforgeFixture::response($body, $status, $headers));
}

function mapped(string $body, int $status = 400, array $headers = []): \Throwable
{
    return PixelforgeErrorParser::from(failedCall($body, $status, $headers), 'pixelforge');
}

it('maps every documented failure onto the exception the sdk expects', function (
    string $body,
    int $status,
    string $exception,
    bool $failoverable,
) {
    $thrown = mapped($body, $status);

    expect($thrown)->toBeInstanceOf($exception)
        ->and($thrown instanceof FailoverableException)->toBe($failoverable)
        // A log line has to say who refused, whichever class the caller ended up catching.
        ->and(strtolower($thrown->getMessage()))->toContain('pixelforge');
})->with([
    'invalid api key' => [PixelforgeFixture::raw('error_invalid_api_key'), 401, InvalidApiKeyException::class, false],
    'validation failed' => [PixelforgeFixture::raw('error_validation_failed'), 422, PixelforgeValidationFailed::class, false],
    'date range too long' => [errorBody('date_range_too_long', 'invalid_request_error'), 422, PixelforgeDateRangeTooLong::class, false],
    'content policy' => [errorBody('content_policy_violation', 'invalid_request_error'), 400, PixelforgeContentBlocked::class, false],
    'not found' => [errorBody('not_found', 'invalid_request_error'), 404, PixelforgeNotFound::class, false],
    'idempotency key reused' => [errorBody('idempotency_key_reused', 'invalid_request_error'), 409, PixelforgeIdempotencyReused::class, false],
    'rate limit exceeded' => [PixelforgeFixture::raw('error_rate_limited'), 429, PixelforgeRateLimited::class, true],
    'concurrency limit exceeded' => [errorBody('concurrency_limit_exceeded', 'rate_limit_error'), 429, PixelforgeRateLimited::class, true],
    'daily limit exceeded' => [errorBody('daily_limit_exceeded', 'rate_limit_error'), 429, PixelforgeRateLimited::class, true],
    'overloaded' => [PixelforgeFixture::raw('error_overloaded'), 503, PixelforgeOverloaded::class, true],
    'a code we have never seen' => [errorBody('billing_frozen'), 402, PixelforgeRequestFailed::class, false],
    'a body that is not json' => ['<html>502 Bad Gateway</html>', 502, PixelforgeRequestFailed::class, false],
]);

it('maps on the code, because the type group is coarse', function () {
    // The docs pair `overloaded` with an api_error type and a rate limit with a rate_limit_error
    // type, but only the code is stable, so a body whose type disagrees must not change the class.
    $thrown = mapped(errorBody('overloaded', 'rate_limit_error'), 503);

    expect($thrown)->toBeInstanceOf(PixelforgeOverloaded::class)
        ->and($thrown)->toBeInstanceOf(ProviderOverloadedException::class);
});

it('keeps the documented status as the exception code', function (string $body, int $status) {
    expect(mapped($body, $status)->getCode())->toBe($status);
})->with([
    [PixelforgeFixture::raw('error_invalid_api_key'), 401],
    [PixelforgeFixture::raw('error_validation_failed'), 422],
    [PixelforgeFixture::raw('error_rate_limited'), 429],
    [PixelforgeFixture::raw('error_overloaded'), 503],
    ['<html>502 Bad Gateway</html>', 502],
]);

it('carries the code and the human message on the exceptions the module owns', function (
    string $body,
    PixelforgeErrorCode $code,
) {
    $thrown = mapped($body, $code->httpStatus() ?? 400);

    // Every class named Pixelforge* is the module's own, and each one has to say which provider
    // code it came from and repeat the sentence the provider wrote, whichever bucket it fell in.
    expect($thrown)->toBeInstanceOf(PixelforgeException::class)
        ->and($thrown->errorCode())->toBe($code)
        ->and($thrown->providerMessage())->toBe('Pixelforge said no [' . $code->value . '].');
})->with([
    'validation failed' => [errorBody('validation_failed', 'invalid_request_error'), PixelforgeErrorCode::ValidationFailed],
    'date range too long' => [errorBody('date_range_too_long', 'invalid_request_error'), PixelforgeErrorCode::DateRangeTooLong],
    'content policy' => [errorBody('content_policy_violation', 'invalid_request_error'), PixelforgeErrorCode::ContentPolicyViolation],
    'not found' => [errorBody('not_found', 'invalid_request_error'), PixelforgeErrorCode::NotFound],
    'idempotency reused' => [errorBody('idempotency_key_reused', 'invalid_request_error'), PixelforgeErrorCode::IdempotencyKeyReused],
]);

it('tells a retrying caller how long to wait', function (
    string $body,
    int $status,
    array $headers,
    ?int $seconds,
    PixelforgeErrorCode $code,
) {
    $thrown = mapped($body, $status, $headers);

    expect($thrown)->toBeInstanceOf(ProvidesRetryAfterSeconds::class)
        ->and($thrown->retryAfterSeconds())->toBe($seconds)
        ->and($thrown->errorCode())->toBe($code);
})->with([
    'the header wins' => [PixelforgeFixture::raw('error_rate_limited'), 429, ['Retry-After' => '7'], 7, PixelforgeErrorCode::RateLimitExceeded],
    'no header, no documented number' => [PixelforgeFixture::raw('error_rate_limited'), 429, [], null, PixelforgeErrorCode::RateLimitExceeded],
    'concurrency defaults to five' => [errorBody('concurrency_limit_exceeded', 'rate_limit_error'), 429, [], 5, PixelforgeErrorCode::ConcurrencyLimitExceeded],
    'daily limit honors its own header' => [errorBody('daily_limit_exceeded', 'rate_limit_error'), 429, ['Retry-After' => '3600'], 3600, PixelforgeErrorCode::DailyLimitExceeded],
    'overloaded defaults to two' => [PixelforgeFixture::raw('error_overloaded'), 503, [], 2, PixelforgeErrorCode::Overloaded],
    'an http date is not a number of seconds' => [errorBody('concurrency_limit_exceeded', 'rate_limit_error'), 429, ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'], 5, PixelforgeErrorCode::ConcurrencyLimitExceeded],
]);

it('surfaces the failing parameter and its field errors', function () {
    $thrown = mapped(PixelforgeFixture::raw('error_validation_failed'), 422);

    expect($thrown)->toBeInstanceOf(PixelforgeValidationFailed::class)
        ->and($thrown->param())->toBe('model')
        ->and($thrown->errors())->toBe([[
            'param' => 'model',
            'type' => 'unknown_parameter',
            'message' => 'Received an unknown parameter',
        ]])
        ->and($thrown->getMessage())->toContain('model');
});

it('leaves param and errors null when the payload omits them', function () {
    $thrown = mapped(errorBody('content_policy_violation', 'invalid_request_error'), 400);

    expect($thrown)->not->toBeInstanceOf(PixelforgeValidationFailed::class);

    $validation = mapped(errorBody('validation_failed', 'invalid_request_error'), 422);

    expect($validation->param())->toBeNull()->and($validation->errors())->toBe([]);
});

it('reads a provider date-range rejection as the same failure the local guard raises', function () {
    // UsageHttpClient throws this class before the request when the window is too wide; the
    // provider throws it too, and both have to land on one type or Phase 3 needs two catch blocks.
    $thrown = mapped(errorBody('date_range_too_long', 'invalid_request_error'), 422);

    expect($thrown)->toBeInstanceOf(PixelforgeValidationFailed::class)
        ->and($thrown->errorCode())->toBe(PixelforgeErrorCode::DateRangeTooLong);
});

it('keeps a request it cannot parse with the status and a snippet of the body', function () {
    $html = str_repeat('<p>Gateway Timeout from the edge proxy</p>', 40);

    $thrown = mapped($html, 504, ['Content-Type' => 'text/html']);

    expect($thrown)->toBeInstanceOf(PixelforgeRequestFailed::class)
        ->and($thrown->getCode())->toBe(504)
        ->and($thrown->errorCode())->toBeNull()
        ->and($thrown->bodySnippet())->toBe(substr($html, 0, 500))
        ->and(strlen($thrown->bodySnippet()))->toBe(500);
});

it('maps an unreachable provider to a failoverable connection exception', function () {
    $connection = new ConnectionException('Could not resolve host: pixelforge.test');

    $thrown = PixelforgeErrorParser::from($connection, 'pixelforge');

    expect($thrown)->toBeInstanceOf(ProviderConnectionException::class)
        ->and($thrown)->toBeInstanceOf(FailoverableException::class)
        ->and($thrown->getPrevious())->toBe($connection);
});

it('passes through anything that is not a provider response', function () {
    // A TypeError inside a DTO is a bug, and renaming it into the provider vocabulary would hide
    // it behind a failover that cannot fix it.
    $bug = new RuntimeException('cannot decode payload');

    expect(PixelforgeErrorParser::from($bug, 'pixelforge'))->toBe($bug);
});

it('still gives the sdk an exception when the error envelope is empty', function () {
    $thrown = mapped('{}', 500);

    expect($thrown)->toBeInstanceOf(PixelforgeRequestFailed::class)
        ->and($thrown->bodySnippet())->toBe('{}');
});
