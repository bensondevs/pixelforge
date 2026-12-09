<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Gateway\Http;

use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeGenerationPage;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;

/**
 * The generations endpoints: submit, read one, page through many, fetch the bytes.
 *
 * The submit body is the sensitive part. Pixelforge documents five keys, and an undocumented one
 * is not ignored but rejected - 400 `validation_failed` - so the client filters to the whitelist
 * rather than passing a caller's array through. That also keeps the local `model` setting out of
 * the request, which matters because the model is configured per environment, not chosen per
 * image, and sending it would be a fourth thing to keep in sync.
 *
 * `Idempotency-Key` is required rather than optional: a queued job that is retried after a
 * timeout must replay the submission instead of paying for a second image.
 */
final class GenerationsHttpClient extends AbstractHttpClient
{
    /**
     * The only keys POST /v1/generations accepts.
     *
     * @var list<string>
     */
    private const array BODY_KEYS = ['prompt', 'size', 'quality', 'reference_images', 'metadata'];

    /**
     * The query filters GET /v1/generations accepts.
     *
     * @var list<string>
     */
    private const array LIST_KEYS = ['status', 'limit', 'cursor', 'created_after', 'created_before'];

    /**
     * @param  array<string, mixed>  $payload  anything the caller knows; only documented keys are sent
     *
     * @throws \Illuminate\Http\Client\RequestException on a non-2xx response
     */
    public function create(array $payload, string $idempotencyKey): PixelforgeGeneration
    {
        $response = $this->send(
            kind: PixelforgeOutboundKind::GenerationCreate,
            method: 'POST',
            uri: 'generations',
            options: ['json' => $this->body($payload)],
            headers: ['Idempotency-Key' => $idempotencyKey],
        );

        return PixelforgeGeneration::fromResponse($this->json($response));
    }

    /**
     * @throws \Illuminate\Http\Client\RequestException on a non-2xx response
     */
    public function retrieve(string $providerGenerationId): PixelforgeGeneration
    {
        $response = $this->send(
            kind: PixelforgeOutboundKind::GenerationRetrieve,
            method: 'GET',
            uri: 'generations/' . rawurlencode($providerGenerationId),
            providerGenerationId: $providerGenerationId,
        );

        return PixelforgeGeneration::fromResponse($this->json($response));
    }

    /**
     * One page of the account's generations, newest first.
     *
     * The cursor is opaque and has to be handed back untouched, so it is passed through as given
     * and the page's `nextCursor` is what the next call should use.
     *
     * @param  array<string, mixed>  $filters
     *
     * @throws \Illuminate\Http\Client\RequestException on a non-2xx response
     */
    public function list(array $filters = []): PixelforgeGenerationPage
    {
        $query = array_intersect_key($filters, array_flip(self::LIST_KEYS));

        $response = $this->send(
            kind: PixelforgeOutboundKind::GenerationList,
            method: 'GET',
            uri: 'generations',
            options: ['query' => $query],
        );

        return PixelforgeGenerationPage::fromPayload($this->json($response));
    }

    /**
     * The raw image bytes behind a generation's pre-signed `image_url`.
     *
     * This is the one call that leaves the api host, so it carries no credentials at all, and its
     * response is the only one that never lands in the log as bytes.
     *
     * A url that has expired answers 404 like any other bad request, which is why the failure comes
     * back in the mapped vocabulary rather than as a bare transport exception: the caller has to be
     * able to tell "the picture is gone" from "the picture failed".
     *
     * @throws \Laravel\Ai\Exceptions\AiException the mapped failure for an answer that was not 2xx
     * @throws \Illuminate\Http\Client\RequestException on a non-2xx response
     */
    public function download(string $imageUrl): string
    {
        $response = $this->send(
            kind: PixelforgeOutboundKind::ImageDownload,
            method: 'GET',
            uri: $imageUrl,
            providerGenerationId: self::generationIdIn($imageUrl),
        );

        return $response->body();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function body(array $payload): array
    {
        $body = [];

        foreach (self::BODY_KEYS as $key) {
            $value = $payload[$key] ?? null;

            // An absent or empty optional key is left out rather than sent as null: the provider
            // applies its own documented default, and a stale local default must not override it.
            if ($value !== null && $value !== []) {
                $body[$key] = $value;
            }
        }

        return $body;
    }

    /**
     * The provider embeds the generation id in the signed image path, which is the only link the
     * download row can be given - the response is a PNG, not json.
     */
    private static function generationIdIn(string $imageUrl): ?string
    {
        $path = parse_url($imageUrl, PHP_URL_PATH);

        if (! is_string($path) || preg_match('#(gen_[0-9A-Za-z]+)(?:\.[a-z0-9]+)?$#', $path, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }
}
