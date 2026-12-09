<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Gateway\Http;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Uri;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;
use PromptEdit\Pixelforge\Support\OutboundRecorder;
use PromptEdit\Pixelforge\Support\PixelforgeConfig;
use PromptEdit\Pixelforge\Support\PixelforgeErrorParser;
use Throwable;

/**
 * The one place that opens a connection to Pixelforge.
 *
 * Keeping the wire mechanics here means a client states what it wants - POST generations, this
 * body, under this idempotency key - and gets the documented base url, the bearer token, the json
 * accept header, the timeouts, the exception on a non-2xx response and the log row for free. It
 * also leaves exactly one place where a credential can end up on the wire, which is the claim a
 * security review will want to be able to check in one screen.
 *
 * An absolute uri is the exception: it is a pre-signed image url, so it goes out as a bare GET -
 * no base url, no token, no accept header. Handing a third-party CDN the api key would be a leak
 * dressed up as a download.
 */
abstract class AbstractHttpClient
{
    /**
     * Whether this client's calls carry the api key. Pricing is the documented exception.
     */
    protected bool $authenticated = true;

    /**
     * The name the AI SDK knows this provider under, which every mapped exception quotes.
     */
    protected string $providerName = 'pixelforge';

    /**
     * The last response this client actually received.
     *
     * Reset before every call, so it can only ever describe the call the caller just made. It
     * exists for one reason: the AI SDK puts the raw HTTP response on every response object, and a
     * caller that builds an SDK response from a DTO (`PixelforgeImageGateway`, the watchers) needs
     * the transport's answer without the client changing its return type into a tuple.
     */
    protected ?Response $lastResponse = null;

    public function __construct(
        protected readonly PixelforgeConfig $config,
        protected readonly OutboundRecorder $recorder,
    ) {}

    /**
     * One call, timed, logged and translated before it returns or throws.
     *
     * A non-2xx response and a dead connection never reach the caller as guzzle exceptions: they go
     * through PixelforgeErrorParser first, so whatever a client throws is already in the AI SDK's
     * vocabulary and already says whether retrying could help.
     *
     * @param  array<string, mixed>  $options  Guzzle request options; `query` is folded into the url
     * @param  array<string, string>  $headers  per-call headers, which win over the defaults
     *
     * @throws \PromptEdit\Pixelforge\Exceptions\Configuration\NotConfigured when a credential is missing
     */
    protected function send(
        PixelforgeOutboundKind $kind,
        string $method,
        string $uri,
        array $options = [],
        array $headers = [],
        ?string $providerGenerationId = null,
    ): Response {
        // A pre-signed url is fetched as-is; everything else hangs off the configured base url.
        $bare = $this->isAbsolute($uri);
        $url = $bare ? $uri : $this->config->baseUrl() . '/' . ltrim($uri, '/');

        if (filled($options['query'] ?? null) && is_array($options['query'])) {
            if (filled($options['query'])) {
                $url = Uri::of($url)
                    ->withQuery($options['query'], merge: false)
                    ->toString();
            }

            unset($options['query']);
        }

        if ($this->authenticated) {
            $this->config->assertReady();
        }

        $headers = [...($bare ? [] : $this->defaultHeaders()), ...$headers];
        $started = hrtime(true);
        $this->lastResponse = null;

        try {
            $response = $this->request($headers)->send($method, $url, $options);

            $this->record($kind, $method, $url, $headers, $options, $response, null, $started, $providerGenerationId);

            return $this->lastResponse = $response;
        } catch (Throwable $throwable) {
            $this->record($kind, $method, $url, $headers, $options, null, $throwable, $started, $providerGenerationId);

            throw PixelforgeErrorParser::from($throwable, $this->providerName);
        }
    }

    /**
     * The response from this client's most recent call, or null when that call never got one.
     */
    public function lastResponse(): ?Response
    {
        return $this->lastResponse;
    }

    /**
     * The decoded json object of a response, ready for a `fromPayload()`/`fromResponse()` call.
     *
     * @return array<string, mixed>
     */
    protected function json(Response $response): array
    {
        $payload = $response->json();

        return is_array($payload) ? $payload : [];
    }

    /**
     * @return array<string, string>
     */
    private function defaultHeaders(): array
    {
        $headers = ['Accept' => 'application/json'];

        if ($this->authenticated) {
            $headers['Authorization'] = 'Bearer ' . $this->config->apiKey();
        }

        return $headers;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function request(array $headers): PendingRequest
    {
        return Http::withHeaders($headers)
            ->timeout($this->config->httpTimeout())
            ->connectTimeout($this->config->connectTimeout())
            ->throw();
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $options
     */
    private function record(
        PixelforgeOutboundKind $kind,
        string $method,
        string $url,
        array $headers,
        array $options,
        ?Response $response,
        ?Throwable $exception,
        float $started,
        ?string $providerGenerationId,
    ): void {
        $this->recorder->record(
            kind: $kind,
            method: $method,
            url: $url,
            requestHeaders: $headers,
            options: $options,
            response: $response,
            exception: $exception,
            durationMs: (int) max(0.0, round((hrtime(true) - $started) / 1_000_000)),
            providerGenerationId: $providerGenerationId,
        );
    }

    private function isAbsolute(string $uri): bool
    {
        return str_starts_with($uri, 'http://') || str_starts_with($uri, 'https://');
    }
}
