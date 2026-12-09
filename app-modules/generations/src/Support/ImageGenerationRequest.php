<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Support;

use Laravel\Ai\Image;
use Laravel\Ai\Responses\ImageResponse;
use PromptEdit\Generations\Models\Generation;

/**
 * The one file in this module allowed to name the AI SDK.
 *
 * Everything else works with a `Generation` row and a `PixelforgeGeneration` object. Keeping the
 * fluent builder behind a single method means the SDK's vocabulary - attachments, timeouts,
 * provider options - never leaks into an action or a job, and the question "what exactly did we ask
 * Pixelforge for?" has exactly one answer to read.
 *
 * The request is built entirely from the row, including the provider and the model. That is
 * deliberate: the row already says which provider it was held against, so reading the config again
 * here would let a mid-flight configuration change split one generation across two providers.
 */
final class ImageGenerationRequest
{
    /**
     * Ask the configured provider for the image the row describes, and wait for it the way the SDK
     * waits.
     *
     * The provider options carry the two links that make the whole lifecycle recoverable: the row's
     * own idempotency key, which turns a retried submission into a replay rather than a second
     * charge, and its uuid, which is how a webhook or a poll finds the row when no response object
     * survives to point at it.
     */
    public function send(Generation $generation): ImageResponse
    {
        return Image::of($generation->prompt)
            ->size($generation->size->value)
            ->quality($generation->quality->value)
            ->attachments($generation->referenceImages())
            ->timeout($generation->waitTimeoutSeconds())
            ->withProviderOptions([
                'idempotency_key' => $generation->idempotency_key,
                'metadata' => [
                    'app_generation_uuid' => $generation->uuid,
                    'user_id' => (string) $generation->user_id,
                ],
            ])
            ->generate($generation->provider, $generation->model);
    }
}
