<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use PromptEdit\Generations\Actions\Webhooks\ApplyWebhookEvent;
use PromptEdit\Generations\Models\GenerationWebhookEvent;
use PromptEdit\Pixelforge\Exceptions\Generation\NotFound;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;

/**
 * Works out what an event this app could not place was about.
 *
 * The delivery arrived, was signed by somebody with our webhook secret, and names a generation that no
 * row here matches. That is usually a race rather than a mystery: Pixelforge can post a finished
 * generation while this app's own create call is still in flight, so the row exists but does not yet
 * carry the provider's id. Rather than answer 204 and drop the event, the controller says 202 and hands
 * the question to this job, which waits out the race and asks the provider directly.
 *
 * It asks with `GET /v1/generations/{id}` and nothing else. A webhook is a statement about a generation
 * that already happened; there is no version of this job that may make the provider generate again, and
 * the one endpoint that cannot do that is the only one it uses.
 */
final class ResolveUnknownGenerationEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * Three looks, two and a half minutes apart, cover the window in which a create response is most
     * likely to land without leaving a settled generation's receipt unresolved for the length of
     * Pixelforge's own retry curve.
     *
     * @var array<int, int>
     */
    public array $backoff = [10, 30];

    public function __construct(
        public GenerationWebhookEvent $delivery,
        public string $providerGenerationId,
    ) {}

    public function handle(GenerationsHttpClient $generations, ApplyWebhookEvent $apply): void
    {
        try {
            $state = $generations->retrieve($this->providerGenerationId);
        } catch (NotFound $e) {
            // A generation Pixelforge says it does not have is not going to appear on the next attempt,
            // so the receipt keeps saying unmatched - and now says why, in the provider's own words,
            // which is the difference between "our webhook missed a row" and "this event was never
            // ours". Then the job stops instead of burning the retries it has left.
            $apply->unmatched(
                $this->delivery,
                error: "Pixelforge has no generation [{$this->providerGenerationId}]: {$e->getMessage()}",
            );

            return;
        }

        // Whatever the provider says now goes through the same writer the delivery did, so a generation
        // the webhook could not place and a poll can place is settled exactly the way any other would
        // be - including being refused, if the row has already moved past it.
        ($apply)(delivery: $this->delivery, state: $state);
    }
}
