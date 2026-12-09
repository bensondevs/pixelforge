<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Support;

use Laravel\Ai\Responses\ImageResponse;
use PromptEdit\Generations\Actions\ApplyGenerationState;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation as PixelforgeGeneration;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;

/**
 * Finds the row a provider answer belongs to, then hands both to the single writer.
 *
 * This is the module's only resolution step, and it exists because the answer usually arrives without
 * anyone holding the row that caused it: a queue job that restarted, a poll that came from the sync
 * command, or a webhook that was posted by a provider with no memory of our primary keys. So the
 * lookup goes the other way round and asks the provider's own object who it is about.
 *
 * The uuid in the metadata is tried first because it is ours and cannot be wrong. The provider's
 * generation id is the fallback, since a webhook can arrive for a row whose create response was never
 * read - and Pixelforge echoes the metadata back on every payload, which is what makes the first
 * lookup work even when the submit response was lost.
 */
final class GenerationStateRecorder
{
    public function __construct(
        private readonly GenerationsHttpClient $generations,
        private readonly ApplyGenerationState $apply,
    ) {}

    /**
     * Record the generation an SDK response stands for.
     *
     * The raw poll is the authoritative one: the SDK's `ImageUsage` folds the provider's five counters
     * into three, and it is the shape that money is computed from. A response with no raw payload was
     * assembled from something that already wrote the row - a stored webhook delivery, say - so there
     * is nothing left to record and `false` is the honest answer.
     */
    public function fromResponse(ImageResponse $response): bool
    {
        $payload = $response->raw?->json();

        if (! is_array($payload)) {
            return false;
        }

        return $this->fromAccepted(PixelforgeGeneration::fromResponse($payload));
    }

    /**
     * Record a generation object this module is already holding.
     */
    public function fromAccepted(PixelforgeGeneration $state): bool
    {
        $generation = $this->resolve($state);

        if ($generation === null) {
            return false;
        }

        return ($this->apply)($generation, $state);
    }

    /**
     * Look the generation up at the provider and record whatever it says now.
     *
     * The one path for a caller that has an id but no payload - a replayed submission, a failure the
     * provider reported by id, a row the sync command found stuck.
     */
    public function fromRow(string $providerGenerationId): bool
    {
        return $this->fromAccepted($this->generations->retrieve($providerGenerationId));
    }

    private function resolve(PixelforgeGeneration $state): ?Generation
    {
        $uuid = $state->metadata['app_generation_uuid'] ?? null;

        if (is_string($uuid) && filled($uuid)) {
            $byUuid = Generation::query()->where('uuid', $uuid)->first();

            if ($byUuid !== null) {
                return $byUuid;
            }
        }

        return Generation::query()->where('provider_generation_id', $state->id)->first();
    }
}
