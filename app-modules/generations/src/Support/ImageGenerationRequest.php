<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Support;

use Laravel\Ai\Exceptions\FailoverableException;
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
     * The longest this call will block on a generation, whatever the row's patience says.
     *
     * Pixelforge documents a two-minute ceiling on its own generations and the SDK will sit on a
     * connection for all of it. A queue job cannot afford that: block past the job's own timeout and
     * the worker kills it mid-request with the generation still running on the provider's side, and a
     * wait that outruns the queue's `retry_after` starts the same submission twice. The patience that
     * is left over belongs to the retry, the webhook and the stale sync - which is exactly what those
     * three are for.
     */
    public const int WAIT_CEILING_SECONDS = 30;

    /**
     * Ask the configured provider for the image the row describes, and wait for it the way the SDK
     * waits.
     *
     * The provider options carry the two links that make the whole lifecycle recoverable: the row's
     * own idempotency key, which turns a retried submission into a replay rather than a second
     * charge, and its uuid, which is how a webhook or a poll finds the row when no response object
     * survives to point at it.
     *
     * @throws FailoverableException
     */
    public function send(Generation $generation): ImageResponse
    {
        return Image::of($generation->prompt)
            ->size($generation->size->value)
            ->quality($generation->quality->value)
            ->attachments($generation->referenceImages())
            ->timeout(self::waitBudget($generation))
            ->withProviderOptions([
                'idempotency_key' => $generation->idempotency_key,
                'metadata' => [
                    'app_generation_uuid' => $generation->uuid,
                    'user_id' => (string) $generation->user_id,
                ],
            ])
            ->generate(
                provider: $generation->provider,
                model: $generation->model,
            );
    }

    /**
     * How long this one call may wait: the deployment's patience, clipped to the ceiling above. A row
     * that asks for less gets less - the ceiling is a limit, not a target.
     */
    public static function waitBudget(Generation $generation): int
    {
        $patience = $generation->waitTimeoutSeconds() ?? self::WAIT_CEILING_SECONDS;

        return min($patience, self::WAIT_CEILING_SECONDS);
    }
}
