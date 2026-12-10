<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Gateway;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Gateway\ImageGateway;
use Laravel\Ai\Contracts\Providers\ImageProvider;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Files\RemoteImage;
use Laravel\Ai\Responses\Data\GeneratedImage;
use Laravel\Ai\Responses\Data\ImageUsage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\ImageResponse;
use PromptEdit\Pixelforge\Contracts\ObservesTerminalGeneration;
use PromptEdit\Pixelforge\Contracts\WatchesProviderGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\WatchedGeneration;
use PromptEdit\Pixelforge\Exceptions\Generation\GenerationFailed;
use PromptEdit\Pixelforge\Exceptions\Generation\TimedOutWaitingForGeneration;
use PromptEdit\Pixelforge\Exceptions\Validation\ValidationFailed;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;
use PromptEdit\Pixelforge\Support\Config;

/**
 * Where an asynchronous provider meets a synchronous contract.
 *
 * The AI SDK's image gateway answers with a picture; Pixelforge answers with an id and finishes the
 * picture some seconds later. This class is the whole of that translation and nothing else: submit
 * the documented body, wait for a terminal state, then hand back an `ImageResponse` whose usage and
 * cost are the provider's own numbers rather than a local guess.
 *
 * Two rules hold the money safe. A request is only made when the answer could be correct - an
 * attachment that cannot become a reference image, or more of them than the key allows, is refused
 * here instead of being billed as a degraded picture. And a generation that was already submitted
 * is never resubmitted on the caller's behalf: a timeout is a failure that says "keep looking", not
 * one that invites a second, equally chargeable attempt.
 */
final readonly class PixelforgeImageGateway implements ImageGateway
{
    public function __construct(
        private GenerationsHttpClient $generations,
        private WatchesProviderGeneration $watcher,
        private ObservesTerminalGeneration $observer,
        private Config $config,
    ) {}

    /**
     * @param ImageProvider $provider
     * @param string $model
     * @param string $prompt
     * @param array<Image> $attachments
     * @param string|null $size
     * @param 'low'|'medium'|'high'|null $quality
     * @param int|null $timeout
     * @param array<string, mixed> $providerOptions
     *
     * @return ImageResponse
     * @throws GenerationFailed
     * @throws ProviderConnectionException
     * @throws RequestException
     * @throws TimedOutWaitingForGeneration
     * @throws ValidationFailed
     */
    public function generateImage(
        ImageProvider $provider,
        string $model,
        string $prompt,
        array $attachments = [],
        ?string $size = null,
        ?string $quality = null,
        ?int $timeout = null,
        array $providerOptions = [],
    ): ImageResponse {
        $options = $provider->defaultImageOptions(
            size: $size,
            quality: $quality,
        );

        $generation = $this->generations->create(
            payload: [
                'prompt' => $prompt,
                'size' => $options['size'] ?? null,
                'quality' => $options['quality'] ?? null,
                'reference_images' => $this->referenceImages($attachments),
                'metadata' => $providerOptions['metadata'] ?? null,
            ],
            idempotencyKey: self::idempotencyKey($providerOptions),
        );

        $watched = $this->waitForTerminalState(
            providerGenerationId: $generation->id,
            timeout: $timeout,
        );

        return $this->respond(
            providerName: $provider->name(),
            model: $model,
            generation: $watched->generation,
            raw: $watched->response,
        );
    }

    /**
     * Poll until the provider says the generation is over, or until the local budget runs out.
     *
     * The first look happens immediately: a generation that a webhook or a fast provider has
     * already finished costs one request and no sleep. Sleeping after checking rather than before
     * is also what keeps a zero-second budget honest - it gives up without ever waiting.
     *
     * @throws TimedOutWaitingForGeneration
     */
    private function waitForTerminalState(string $providerGenerationId, ?int $timeout): WatchedGeneration
    {
        $budget = $timeout ?? $this->config->waitTimeout();
        $deadline = now()->addSeconds($budget);

        while (true) {
            $watched = $this->watcher->terminalState($providerGenerationId);

            if ($watched->isTerminal()) {
                return $watched;
            }

            if (! $deadline->greaterThan(now())) {
                throw TimedOutWaitingForGeneration::waiting(
                    $providerGenerationId,
                    $budget,
                    $watched->generation->status,
                );
            }

            $several = $this->config->pollInterval();

            Sleep::for($several)->seconds();
        }
    }

    /**
     * Assemble the SDK response, or raise the failure the provider reported.
     *
     * The observer is called on both paths - a failed generation still owes the user an explanation
     * and a reconciliation still owes the account a row - and always with the DTO rather than the
     * response, because on the success path the response is a PNG and on the failed one it is a
     * generation object that has no raw payload worth keeping.
     *
     * @throws ProviderConnectionException
     * @throws GenerationFailed
     */
    private function respond(
        string $providerName,
        string $model,
        Generation $generation,
        ?Response $raw,
    ): ImageResponse {
        if ($generation->failed()) {
            $this->observer->observe($generation);

            throw GenerationFailed::fromGeneration($generation);
        }

        $file = $this->download(
            generation: $generation,
            providerName: $providerName,
        );

        $image = new GeneratedImage(
            image: base64_encode($file),
            mimeType: 'image/png',
        );

        $response = new ImageResponse(
            images: new Collection([$image]),
            usage: $generation->usage?->toImageUsage() ?? new ImageUsage,
            meta: new Meta($providerName, $model),
        );

        $this->observer->observe($generation);

        return $response->withRawResponse($raw);
    }

    /**
     * Pixelforge serves the picture from a pre-signed url, so this is the one call whose failure says
     * nothing about the generation.
     *
     * The generation ran and was charged; an expired or unreachable url is a delivery problem, and
     * the only useful statement to make about it is that another attempt at the same generation may
     * well succeed. Anything that is not a transport or provider failure stays as it is, because a
     * bug in this class must not be dressed up as somebody else's outage.
     *
     * @throws ProviderConnectionException
     */
    private function download(Generation $generation, string $providerName): string
    {
        try {
            return $this->generations->download(imageUrl: $generation->imageUrl);
        } catch (AiException | RequestException $failure) {
            throw ProviderConnectionException::forProvider(
                provider: $providerName,
                previous: $failure,
            );
        }
    }

    /**
     * The reference images the body may carry, or a refusal before anything is sent.
     *
     * Pixelforge takes these by url and never downloads anything itself: it fetches the url and
     * bills 765 input-image tokens for the privilege. A local or stored image therefore has two
     * wrong answers - upload it through an endpoint the SDK expects to be unnecessary, or drop it
     * and bill the user for a picture that ignores what they attached - so it gets a third: refuse.
     *
     * @param  array<Image>  $attachments
     * @return list<string>
     *
     * @throws ValidationFailed
     */
    private function referenceImages(array $attachments): array
    {
        $urls = [];

        foreach ($attachments as $attachment) {
            if (! $attachment instanceof RemoteImage) {
                throw self::refused(
                    'Pixelforge accepts reference images by url only, so a '
                    . get_debug_type($attachment)
                    . ' cannot be sent as one.',
                );
            }

            $urls[] = $attachment->url;
        }

        $limit = $this->config->maxReferenceImages();

        if (count($urls) > $limit) {
            throw self::refused(
                "Pixelforge takes at most {$limit} reference images; " . count($urls) . ' were attached.',
            );
        }

        return $urls;
    }

    /**
     * @param  array<string, mixed>  $providerOptions
     */
    private static function idempotencyKey(array $providerOptions): string
    {
        $key = $providerOptions['idempotency_key'] ?? null;

        // A caller that passes a key is saying "this attempt may be replayed, do not pay twice".
        // Without one the best available answer is a fresh uuid: the submission is still safe to send
        // (the header is required), it just cannot deduplicate a retry.
        if (is_string($key) && filled($key)) {
            return $key;
        }

        return (string) Str::uuid();
    }

    /**(string)
     * A local refusal that reads like the provider's own 422, because it is the same complaint.
     */
    private static function refused(string $reason): ValidationFailed
    {
        return new ValidationFailed(
            message: 'Pixelforge cannot be asked for this image: ' . $reason,
            param: 'reference_images',
        );
    }
}
