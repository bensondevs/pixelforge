<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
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
use Throwable;

/**
 * The only place Pixelforge's vocabulary becomes the AI SDK's.
 *
 * Two decisions hold this together. The first is that the lookup keys on `error.code` and never on
 * `error.type` or the status: the type group is coarse, the status is shared by unrelated failures,
 * and the code is the only field the documentation promises to keep stable. The second is that the
 * result is a statement about retrying, expressed through the SDK's own classes - an exception that
 * implements `FailoverableException` is worth another provider, everything else is a decision the
 * user has to hear about.
 *
 * The SDK's `HandlesFailoverErrors` trait is deliberately not reused: it is keyed to other vendors'
 * payloads and retries inline, which would fight the `Retry-After`-aware backoff the queue job
 * needs. Only its exception vocabulary is borrowed.
 */
final class PixelforgeErrorParser
{
    public static function from(Throwable $e, string $providerName): Throwable
    {
        if ($e instanceof ConnectionException) {
            return ProviderConnectionException::forProvider($providerName, 0, $e);
        }

        if (! $e instanceof RequestException) {
            // Nothing came back from the provider to interpret - a decoding bug, a bad url, an
            // interrupt. Renaming it into the provider vocabulary would hide it behind a failover
            // that cannot fix it.
            return $e;
        }

        $response = $e->response;
        $status = $response->status();
        $error = self::errorOf($response);
        $code = PixelforgeErrorCode::tryFromProvider(
            isset($error['code']) && is_string($error['code']) ? $error['code'] : null
        );
        $providerMessage = isset($error['message']) && is_string($error['message']) ? $error['message'] : null;

        return match ($code) {
            // Thrown as-is: the SDK's own key error is already a RequestException, already carries
            // the response, and is already the one thing its failover logic refuses to retry.
            PixelforgeErrorCode::InvalidApiKey => new InvalidApiKeyException($providerName, $response),
            PixelforgeErrorCode::ValidationFailed => self::validation(
                PixelforgeValidationFailed::class, $code, $status, $providerMessage, $error, $e
            ),
            PixelforgeErrorCode::DateRangeTooLong => self::validation(
                PixelforgeDateRangeTooLong::class, $code, $status, $providerMessage, $error, $e
            ),
            PixelforgeErrorCode::ContentPolicyViolation => self::domain(
                PixelforgeContentBlocked::class, $code, $status, $providerMessage, $e
            ),
            PixelforgeErrorCode::NotFound => self::domain(
                PixelforgeNotFound::class, $code, $status, $providerMessage, $e
            ),
            PixelforgeErrorCode::IdempotencyKeyReused => self::domain(
                PixelforgeIdempotencyReused::class, $code, $status, $providerMessage, $e
            ),
            PixelforgeErrorCode::RateLimitExceeded,
            PixelforgeErrorCode::ConcurrencyLimitExceeded,
            PixelforgeErrorCode::DailyLimitExceeded => new PixelforgeRateLimited(
                self::describe($code, $providerMessage),
                $status,
                $e,
                $code,
                $providerMessage,
                self::retryAfter($response, $code),
            ),
            PixelforgeErrorCode::Overloaded => new PixelforgeOverloaded(
                self::describe($code, $providerMessage),
                $status,
                $e,
                $code,
                $providerMessage,
                self::retryAfter($response, $code),
            ),
            // The two in-object codes have no HTTP meaning on their own, and an unknown code has no
            // mapping at all: both land in the bucket that says "look at the body".
            PixelforgeErrorCode::GenerationFailed,
            PixelforgeErrorCode::InternalError,
            null => new PixelforgeRequestFailed(
                self::unexpected($status, $providerMessage),
                $status,
                $e,
                $code,
                $providerMessage,
                self::snippet($response),
            ),
        };
    }

    /**
     * @param  class-string<PixelforgeException>  $class
     */
    private static function domain(
        string $class,
        PixelforgeErrorCode $code,
        int $status,
        ?string $providerMessage,
        RequestException $e,
    ): PixelforgeException {
        return new $class(self::describe($code, $providerMessage), $status, $e, $code, $providerMessage);
    }

    /**
     * @param  class-string<PixelforgeValidationFailed>  $class
     * @param  array<string, mixed>  $error
     */
    private static function validation(
        string $class,
        PixelforgeErrorCode $code,
        int $status,
        ?string $providerMessage,
        array $error,
        RequestException $e,
    ): PixelforgeValidationFailed {
        return new $class(
            self::describe($code, $providerMessage),
            $status,
            $e,
            $code,
            $providerMessage,
            isset($error['param']) && is_string($error['param']) ? $error['param'] : null,
            self::fieldErrors($error),
        );
    }

    /**
     * The envelope the api reference documents, or an empty array for a body that is not json.
     *
     * @return array<string, mixed>
     */
    private static function errorOf(Response $response): array
    {
        $payload = $response->json();
        $error = is_array($payload) ? ($payload['error'] ?? null) : null;

        return is_array($error) ? $error : [];
    }

    /**
     * @param  array<string, mixed>  $error
     * @return list<array<string, mixed>>
     */
    private static function fieldErrors(array $error): array
    {
        $errors = $error['errors'] ?? null;

        if (! is_array($errors)) {
            return [];
        }

        return array_values(array_filter($errors, is_array(...)));
    }

    /**
     * The header when it is a number of seconds, the documented default otherwise.
     *
     * An HTTP-date `Retry-After` is not parseable into a wait without a clock comparison the queue
     * would have to redo anyway, so it falls through to the default the code documents.
     */
    private static function retryAfter(Response $response, PixelforgeErrorCode $code): ?int
    {
        $header = $response->header('Retry-After');

        return ctype_digit($header) ? (int) $header : $code->defaultRetryAfterSeconds();
    }

    private static function describe(PixelforgeErrorCode $code, ?string $providerMessage): string
    {
        $message = $providerMessage ?? $code->label();

        return 'Pixelforge error [' . $code->getKey() . ']: ' . $message;
    }

    private static function unexpected(int $status, ?string $providerMessage): string
    {
        return 'Pixelforge failed with an undocumented response [' . $status . ']: '
            . ($providerMessage ?? 'no error code in the payload');
    }

    /**
     * Enough of the body to tell a proxy error page from a provider 500.
     */
    private static function snippet(Response $response): ?string
    {
        $body = $response->body();

        return blank($body) ? null : substr(
            string: $body,
            offset: 0,
            length: PixelforgeRequestFailed::SNIPPET_LENGTH,
        );
    }
}
