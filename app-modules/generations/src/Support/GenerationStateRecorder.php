<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Support;

use Illuminate\Contracts\Database\Eloquent\Builder;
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
final readonly class GenerationStateRecorder
{
    public function __construct(
        private GenerationsHttpClient $generations,
        private ApplyGenerationState $apply,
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

        $state = PixelforgeGeneration::fromResponse($payload);

        return $this->fromAccepted($state);
    }

    /**
     * Record a generation object this module is already holding.
     */
    public function fromAccepted(PixelforgeGeneration $state): bool
    {
        $generation = $this->resolve($state);

        if (! $generation instanceof Generation) {
            return false;
        }

        return ($this->apply)(
            generation: $generation,
            state: $state,
        );
    }

    /**
     * Look the generation up at the provider and record whatever it says now.
     *
     * The one path for a caller that has an id but no payload - a replayed submission, a failure the
     * provider reported by id, a row the sync command found stuck.
     */
    public function fromRow(string $providerGenerationId): bool
    {
        $state = $this->generations->retrieve($providerGenerationId);

        return $this->fromAccepted($state);
    }

    /**
     * The row a provider object belongs to, or null when nothing here matches it.
     *
     * Public because the webhook path asks the same question before it decides whether an event can be
     * applied at all - one matching rule, shared by both writers rather than restated in the second.
     */
    public function resolve(PixelforgeGeneration $state): ?Generation
    {
        return Generation::query()
            ->when(
                filled($uuid = $state->metadata['app_generation_uuid'] ?? null),
                fn (Builder $query) => $query
                    ->where('uuid', $uuid)
                    ->orWhere('provider_generation_id', $state->id),
                fn (Builder $query) => $query
                    ->where('provider_generation_id', $state->id),
            )
            ->first();
    }
}
