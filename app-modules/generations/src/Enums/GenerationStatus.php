<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;
use PromptEdit\Pixelforge\Enums\GenerationStatus as PixelforgeGenerationStatus;

/**
 * The lifecycle this app owns, which is one state longer than the provider's.
 *
 * Pixelforge starts counting at `queued`, but a generation exists here from the moment its row is
 * written and its credits are held - before any HTTP call has been answered. `submitting` is that
 * gap made visible: it is the only state in which a hold is outstanding with nothing on the
 * provider's side to reconcile it against, so a stuck row is a bug in our queue rather than a slow
 * image.
 *
 * The rest of the enum exists to answer one question that three writers ask independently - the
 * queued submit job, the webhook handler and the stale-sync command - without talking to each
 * other: may this row move? Pixelforge documents that deliveries arrive out of order and at least
 * once, so the answer has to be a property of the state itself. Encoding it as an ordering is what
 * lets all three agree: a generation may move forward, may move to either terminal state, and never
 * moves once it has finished.
 */
enum GenerationStatus: string
{
    use EnumExtension;

    case Submitting = 'submitting';

    case Queued = 'queued';

    case Processing = 'processing';

    case Succeeded = 'succeeded';

    case Failed = 'failed';

    /**
     * How far through the lifecycle this state is, used only to compare against another state.
     *
     * Both terminal states share a rank on purpose: succeeded and failed are not ordered relative to
     * each other, they are both simply finished, and anything that ranked one above the other would
     * let a late `failed` delivery overwrite a generation that already produced an image.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Submitting => 1,
            self::Queued => 2,
            self::Processing => 3,
            self::Succeeded, self::Failed => 4,
        };
    }

    /**
     * Nothing will ever change this generation again, so its cost is final.
     */
    public function isTerminal(): bool
    {
        return $this->rank() === self::Succeeded->rank();
    }

    /**
     * Still moving: the row is worth polling, and a webhook may still arrive for it.
     */
    public function isInProgress(): bool
    {
        return ! $this->isTerminal();
    }

    /**
     * Did the user owe money for this? Only a finished image is captured; everything else is
     * covered by a hold that gets released.
     */
    public function isBillable(): bool
    {
        return $this->is(self::Succeeded);
    }

    /**
     * May a writer move this row from the state it is in to `$next`?
     *
     * Forward is always allowed, including skipping states - a webhook can land before our own job
     * records the create response, and refusing it would leave the row held forever. Backwards is
     * never allowed, and a terminal state accepts nothing at all, not even a duplicate of itself, so
     * a replayed `succeeded` delivery cannot run the settle path a second time.
     */
    public function canTransitionTo(self $next): bool
    {
        if ($this->isTerminal()) {
            return false;
        }

        return $next->rank() >= $this->rank();
    }

    /**
     * The provider's word for a state, translated into ours.
     *
     * Total by construction: Pixelforge names four states and all four have a home here. A fifth
     * would fail to compile rather than be silently mapped onto something nearby.
     */
    public static function fromProvider(PixelforgeGenerationStatus $provider): self
    {
        return match ($provider) {
            PixelforgeGenerationStatus::Queued => self::Queued,
            PixelforgeGenerationStatus::Processing => self::Processing,
            PixelforgeGenerationStatus::Succeeded => self::Succeeded,
            PixelforgeGenerationStatus::Failed => self::Failed,
        };
    }

    /**
     * The states whose rows still move, for a query that has to select more than one generation.
     *
     * Both lists come from the cases themselves rather than being written out, so adding a state is
     * one edit instead of three - and a scope that quietly stopped matching is the kind of bug a
     * held-without-settling row only reveals in production.
     *
     * The cases are handed over untranslated: the query builder unwraps an enum binding to its
     * value, so a caller filtering a status column never has to map the list into strings first.
     *
     * @return list<self>
     */
    public static function inProgressCases(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $status) => $status->isInProgress(),
        ));
    }

    /**
     * @return list<self>
     */
    public static function terminalCases(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $status) => $status->isTerminal(),
        ));
    }

    public function label(): string
    {
        return match ($this) {
            self::Submitting => 'Submitting',
            self::Queued => 'Queued',
            self::Processing => 'Processing',
            self::Succeeded => 'Succeeded',
            self::Failed => 'Failed',
        };
    }
}
