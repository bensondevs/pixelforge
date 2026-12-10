<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Actions;

use Illuminate\Support\Facades\DB;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Jobs\StoreGenerationImage;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation as PixelforgeGeneration;

/**
 * The single writer for whatever Pixelforge says about a generation.
 *
 * Four callers reach this method - the queued submit job, the SDK's own wait loop, a webhook delivery
 * and the stale-sync command - in any order, more than once, and knowing nothing about each other.
 * They agree because they all ask the same question here: may this row move? The answer is a property
 * of the two states rather than of timing, which is the only kind of answer four uncoordinated
 * writers can share.
 *
 * The row is re-read from the database under a lock instead of being taken from the caller's model,
 * because the caller may have been holding it across an HTTP round trip. That race is the expensive
 * one: the loser would settle a generation that was already settled and release a hold somebody
 * else had already captured.
 *
 * Returning false is a result, not a failure. A caller that is told "no" has lost nothing - the row is
 * further along than the payload it was holding, which is the outcome it wanted anyway.
 *
 * A write that reaches a finish is also a money event, so it settles in the same transaction: a row that
 * says succeeded but was never billed would leave the difference to be guessed at later, by whichever
 * report noticed it. Storing the picture is the one part that waits, because it costs the provider a
 * request and nobody should pay one inside a database transaction.
 */
final readonly class ApplyGenerationState
{
    public function __construct(private SettleGenerationCost $settleGenerationCost) {}

    /**
     * Record the provider's answer on the row, if the row is allowed to move.
     */
    public function __invoke(Generation $generation, PixelforgeGeneration $state): bool
    {
        return DB::transaction(function () use ($generation, $state): bool {
            $row = Generation::query()
                ->whereKey($generation->getKey())
                ->lockForUpdate()
                ->first();

            if (blank($row)) {
                return false;
            }

            $status = GenerationStatus::fromProvider($state->status);

            if (! $row->status->canTransitionTo($status) && ! self::owedSettlement($row, $status)) {
                return false;
            }

            $recorded = $row->forceFill([
                'provider_generation_id' => $state->id,
                'status' => $status,
                'usage' => $state->usage?->toArray(),
                'rates' => $state->rates,
                'image_url' => $state->imageUrl,
                'image_url_expires_at' => $state->imageUrlExpiresAt,
                'provider_error_code' => self::errorCode($state),
                'provider_error_message' => $state->error?->message,
                // The provider's clock, not ours: a history page has to say when the picture was made
                // even when this app only learnt about it hours later. A payload that omits a moment
                // leaves the one already stored rather than erasing it.
                'submitted_at' => $state->createdAt ?? $row->submitted_at,
                'started_at' => $state->startedAt ?? $row->started_at,
                'completed_at' => $state->completedAt ?? $row->completed_at,
                'event_sequence' => $row->event_sequence + 1,
                'last_synced_at' => now(),
            ])->save();

            if ($recorded && $status->isTerminal()) {
                ($this->settleGenerationCost)($row);

                if ($status->isBillable() && filled($row->image_url)) {
                    StoreGenerationImage::dispatch($row)->afterCommit();
                }
            }

            return $recorded;
        });
    }

    /**
     * The code exactly as the provider spelled it, so a later reconciliation can join on it. Null for
     * a generation that is not failing.
     */
    private static function errorCode(PixelforgeGeneration $state): ?string
    {
        $code = $state->error?->code;

        return is_string($code) && filled($code) ? $code : null;
    }

    /**
     * Is this the same finished state the row already holds, with the billing still missing?
     *
     * A terminal row accepts nothing, and that rule is what stops a replayed delivery from settling
     * twice. One case has to get past it: a payload that said `succeeded` but carried no rates could
     * not be priced, and the settle path records that honestly by leaving `settled_at` empty. Refusing
     * to look again would hold those credits for ever, so the numberless finish is revisited by the
     * stale-sync command - and nothing else, because a row that has been billed is excluded by the
     * timestamp alone. SettleGenerationCost is idempotent on top of that, so even a race between two
     * writers moves the money once.
     */
    private static function owedSettlement(Generation $row, GenerationStatus $status): bool
    {
        return $status->isTerminal() && $row->status->is($status) && blank($row->settled_at);
    }
}
