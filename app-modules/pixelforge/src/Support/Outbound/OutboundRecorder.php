<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support\Outbound;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;
use PromptEdit\Pixelforge\Models\PixelforgeOutbound;
use PromptEdit\Pixelforge\Support\Config;
use Throwable;

/**
 * Turns one Pixelforge call into one log row, without ever becoming a reason for the call to fail.
 *
 * The recorder sees the request in its most dangerous form: a header carrying the production api
 * key, a body that may inline a base64 image, and a response that is sometimes a whole PNG. So the
 * rules are the boring ones - mask the credential to the four characters that identify which key
 * was used, replace anything secret-shaped wherever it appears, store a `{binary, bytes}` stub
 * instead of bytes, and cut the rest at a configured limit.
 *
 * The other rule is that this is a debug aid, not a dependency. Generations are billable the
 * moment the provider accepts them; a log write that throws must not make the caller believe the
 * submission failed and retry it. Every write is therefore guarded, and a failure is reported and
 * swallowed.
 */
final class OutboundRecorder
{
    /**
     * What a secret looks like once it has been masked.
     */
    private const string MASK = '***';

    /**
     * Only fingerprint a token this long: below it, four characters are a meaningful share of
     * the secret rather than an identifier.
     */
    private const int FINGERPRINT_MIN_LENGTH = 12;

    /**
     * Exception messages are already summarised by the HTTP client; this only bounds the column.
     */
    private const int EXCEPTION_LIMIT = 1000;

    public function __construct(private readonly Config $config) {}

    /**
     * @param  array<string, string>  $requestHeaders  exactly what went on the wire, pre-masking
     * @param  array<string, mixed>  $options  the Guzzle request options
     */
    public function record(
        PixelforgeOutboundKind $kind,
        string $method,
        string $url,
        array $requestHeaders = [],
        array $options = [],
        ?Response $response = null,
        ?Throwable $exception = null,
        int $durationMs = 0,
        ?string $providerGenerationId = null,
    ): void {
        if (! $this->config->recordsOutbounds()) {
            return;
        }

        $response ??= $this->responseOf($exception);

        try {
            PixelforgeOutbound::query()->create([
                'kind' => $kind->value,
                'method' => strtoupper($method),
                'url' => $this->text($url),
                'request_headers' => $this->headers($requestHeaders),
                'request_body' => $this->requestBody($options),
                'response_status' => $response?->status(),
                'response_headers' => blank($response) ? null : $this->scrub($response->headers()),
                'response_body' => $this->responseBody($kind, $response),
                'duration_ms' => $durationMs,
                'exception' => blank($exception) ? null : $this->exceptionMessage($exception),
                'provider_generation_id' => $providerGenerationId ?? $this->generationIdOf($kind, $response),
            ]);
        } catch (Throwable $throwable) {
            Log::error('Could not record a Pixelforge request.', [
                'kind' => $kind->value,
                'url' => $this->text($url),
                'exception' => $throwable::class . ': ' . $throwable->getMessage(),
            ]);
        }
    }

    /**
     * The response a transport exception is carrying, if it got that far.
     */
    private function responseOf(?Throwable $exception): ?Response
    {
        if ($exception instanceof RequestException) {
            return $exception->response;
        }

        return null;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function headers(array $headers): array
    {
        $stored = [];

        foreach ($headers as $name => $value) {
            $stored[$name] = strtolower($name) === 'authorization'
                ? $this->maskAuthorization($value)
                : $this->text($value);
        }

        return $stored;
    }

    /**
     * `Bearer pk_live_0123456789abcdef` becomes `Bearer ***cdef` - enough to tell two
     * environment keys apart, useless anywhere else.
     */
    private function maskAuthorization(string $header): string
    {
        $split = strrpos($header, ' ');

        if ($split === false) {
            return $this->maskToken($header);
        }

        return substr($header, 0, $split + 1) . $this->maskToken(substr($header, $split + 1));
    }

    private function maskToken(string $token): string
    {
        return self::MASK . (strlen($token) > self::FINGERPRINT_MIN_LENGTH ? substr($token, -4) : '');
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    private function requestBody(array $options): ?array
    {
        $json = $options['json'] ?? null;

        return is_array($json) ? $this->scrub($json) : null;
    }

    /**
     * Recursively prepares whatever came out of the request or response for a database column.
     */
    private function scrub(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->scrub($item), $value);
        }

        if (! is_string($value)) {
            return $value;
        }

        if ($this->isDataUrl($value)) {
            return ['binary' => true, 'bytes' => strlen($value)];
        }

        if (strlen($value) > $this->config->outboundBodyLimit()) {
            return ['truncated' => true, 'bytes' => strlen($value)];
        }

        return $this->text($value);
    }

    private function isDataUrl(string $value): bool
    {
        return str_starts_with($value, 'data:') && str_contains($value, ';base64,');
    }

    /**
     * A plain string with every configured secret replaced. Used for the places a stub would be
     * wrong: the url, a header value and the raw response body.
     */
    private function text(string $value): string
    {
        foreach ([$this->config->apiKey(), $this->config->webhookSecret()] as $secret) {
            if (filled($secret)) {
                $value = str_replace($secret, self::MASK, $value);
            }
        }

        return $value;
    }

    private function responseBody(PixelforgeOutboundKind $kind, ?Response $response): ?string
    {
        if (! $response instanceof Response) {
            return null;
        }

        $body = $response->body();

        // An image response is megabytes of something no column should hold. An error response
        // from the same kind of call, though, is json, and that is the one thing worth keeping.
        if ($kind->carriesBinaryBody() && ! json_validate($body)) {
            return (string) json_encode(['binary' => true, 'bytes' => strlen($body)], JSON_THROW_ON_ERROR);
        }

        $limit = $this->config->outboundBodyLimit();

        return strlen($body) <= $limit
            ? $this->text($body)
            : substr($this->text($body), 0, $limit) . '...[truncated]';
    }

    private function exceptionMessage(Throwable $exception): string
    {
        return $this->text(substr(
            string: $exception::class . ': ' . $exception->getMessage(),
            offset: 0,
            length: self::EXCEPTION_LIMIT,
        ));
    }

    private function generationIdOf(PixelforgeOutboundKind $kind, ?Response $response): ?string
    {
        if (! $kind->relatesToGeneration() || blank($response)) {
            return null;
        }

        return $response->json('id');
    }
}
