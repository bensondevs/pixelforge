<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Actions\Webhooks;

use InvalidArgumentException;
use PromptEdit\Generations\Actions\ApplyGenerationState;
use PromptEdit\Generations\Enums\WebhookOutcome;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Models\GenerationWebhookEvent;
use PromptEdit\Generations\Support\GenerationStateRecorder;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation as PixelforgeGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\Webhooks\Event;

/**
 * The only writer of generation state that a webhook may trigger.
 *
 * A delivery is not a poll and not a queue job: it arrives unasked, more than once, in any order, and
 * sometimes before this app has finished the request it describes. So the whole decision - whether this
 * event is new, whether it can be believed, which row it belongs to and whether that row is allowed to
 * move - happens here rather than in the controller, the middleware or the job, and every one of them
 * ends up writing the receipt through the same five columns.
 *
 * The outcome is chosen so that each of the four answers can be told apart later. `ignored_duplicate`
 * means the dedupe worked. `ignored_stale` means a late delivery lost a race against a writer that got
 * here first, which is the correct result and not a bug. `unmatched` means the event belongs to a
 * generation this app never recorded, which is the only one of the four worth a support ticket.
 *
 * `applied_at` is the gate rather than the row's mere existence. That distinction is the whole safety
 * argument: an attempt that committed the generation write and then died before stamping the receipt
 * would otherwise be refused forever, losing a terminal event nobody can recover without a human
 * noticing. Reaching the same generation twice is harmless, because the transition rule and the
 * generation-keyed ledger entries below it already decide what may happen more than once.
 */
final readonly class ApplyWebhookEvent
{
    public function __construct(
        private GenerationStateRecorder $recorder,
        private ApplyGenerationState $apply,
    ) {}

    /**
     * Act on one recorded delivery, and say what came of it.
     *
     * `$state` is what the provider says the generation looks like. The webhook path leaves it null and
     * reads it back out of the receipt, since that is the payload Pixelforge signed; a caller that went
     * to the provider for the answer - the unmatched-event job, the stale sync - passes the fresher one
     * it is already holding.
     */
    public function __invoke(GenerationWebhookEvent $delivery, ?PixelforgeGeneration $state = null): WebhookOutcome
    {
        if (! $delivery->signature_valid) {
            // Nothing may move on the strength of a delivery this app could not authenticate. The
            // controller refuses before reaching here; the guard is what keeps a replayed job or a
            // hand-run command from treating an unverified row as a source of truth.
            return $delivery->outcome;
        }

        if (filled($delivery->applied_at)) {
            return $this->stamp($delivery, outcome: WebhookOutcome::IgnoredDuplicate);
        }

        $state ??= $this->state($delivery);

        if (! $state instanceof PixelforgeGeneration) {
            return $this->unmatched(
                $delivery,
                error: "The Pixelforge event [{$delivery->event_id}] carries no generation this app can price.",
            );
        }

        // The same matching rule every other writer uses: the uuid this app sent, then the provider's own
        // id. Sharing it is the point - two rules would disagree about which row a delivery belongs to,
        // and the disagreement would be settled by timing.
        $generation = $this->recorder->resolve($state);

        if ($generation === null) {
            return $this->unmatched($delivery, error: "No generation this app recorded matches Pixelforge [{$state->id}].");
        }

        $applied = ($this->apply)(generation: $generation, state: $state);

        return $this->stamp(
            delivery: $delivery,
            outcome: $applied ? WebhookOutcome::Applied : WebhookOutcome::IgnoredStale,
            generation: $generation,
            applied: $applied,
        );
    }

    /**
     * Record that an event could not be placed, with the reason somebody will ask for later.
     */
    public function unmatched(GenerationWebhookEvent $delivery, string $error): WebhookOutcome
    {
        return $this->stamp($delivery, outcome: WebhookOutcome::Unmatched, error: $error);
    }

    /**
     * The generation as the receipt describes it, or null when the stored payload is not something this
     * code knows how to price. A receipt that cannot be replayed is evidence, not an instruction.
     */
    private function state(GenerationWebhookEvent $delivery): ?PixelforgeGeneration
    {
        try {
            return Event::fromPayload($delivery->payload, $delivery->type)->generation;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function stamp(
        GenerationWebhookEvent $delivery,
        WebhookOutcome $outcome,
        ?Generation $generation = null,
        ?string $error = null,
        bool $applied = false,
    ): WebhookOutcome {
        $delivery->forceFill([
            // A link once made is kept: an event that turned out to be a duplicate still belongs to the
            // row it duplicated, and a receipt that lost its generation would read as a failure.
            'generation_id' => $generation?->getKey() ?? $delivery->generation_id,
            'outcome' => $outcome,
            'error' => $error,
            'applied_at' => $applied ? ($delivery->applied_at ?? now()) : $delivery->applied_at,
        ])->save();

        return $outcome;
    }
}
