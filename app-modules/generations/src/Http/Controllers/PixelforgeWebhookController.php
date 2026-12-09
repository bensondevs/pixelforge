<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Http\Controllers;

use PromptEdit\Generations\Actions\Webhooks\ApplyWebhookEvent;
use PromptEdit\Generations\Enums\WebhookOutcome;
use PromptEdit\Generations\Http\Requests\Webhooks\PixelforgeWebhookRequest;
use PromptEdit\Generations\Jobs\ResolveUnknownGenerationEvent;
use PromptEdit\Generations\Models\GenerationWebhookEvent;
use PromptEdit\Pixelforge\DataTransferObjects\Webhooks\Event;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers Pixelforge, quickly.
 *
 * The api reference gives a receiver ten seconds before it counts a delivery as failed and starts the
 * retry curve, which is why this controller does almost nothing: the signature was checked and the
 * receipt written by the middleware, the shape was checked by the FormRequest, and the decision belongs
 * to `ApplyWebhookEvent`. Anything slower than that - asking the provider what a generation looks like,
 * fetching the picture it produced - is a job's work, and the 202 below is how the endpoint buys the time
 * to hand it over.
 *
 * Every status this file returns is chosen for what the provider will do next. A 2xx ends the event's
 * life; a 400 or a 422 means Pixelforge tries again in 10s, 30s, 2m, 10m and 15m. Refusing to take a
 * delivery this app cannot believe is therefore not a rejection but a request to send it properly.
 */
final readonly class PixelforgeWebhookController
{
    public function __construct(private ApplyWebhookEvent $apply) {}

    public function __invoke(PixelforgeWebhookRequest $request): Response
    {
        if ($request->isPing()) {
            // The dashboard's connectivity test. It names no generation, so there is nothing to say
            // except that we are listening.
            return response()->noContent();
        }

        $delivery = $request->receipt();

        // A delivery with an event id is recorded by the middleware before it is read, so a missing
        // receipt can only mean the insert failed - the database is refusing to write, not us.
        abort_if(
            boolean: ! $delivery instanceof GenerationWebhookEvent,
            code: 422,
            message: 'The Pixelforge delivery could not be recorded.',
        );

        abort_unless(
            boolean: $delivery->signature_valid,
            code: 400,
            message: 'The Pixelforge signature does not match this delivery.',
        );

        // Route middleware runs before this request's validation, so the payload was never required to
        // parse. Anything this code cannot read is not something it may act on either.
        $event = $request->event();

        abort_unless(
            boolean: $event instanceof Event,
            code: 422,
            message: 'The Pixelforge event could not be read.',
        );

        $outcome = ($this->apply)(
            delivery: $delivery,
            state: $event->generation,
        );

        if ($outcome->isNot(WebhookOutcome::Unmatched)) {
            return response()->noContent();
        }

        ResolveUnknownGenerationEvent::dispatch(
            $delivery,
            (string) $request->providerGenerationId(),
        );

        // 202 rather than 204: the event was accepted, and its story is not finished. Answering 204
        // would tell Pixelforge the delivery is complete while this app still does not know which
        // generation it was about.
        return response()->json(['status' => 'unmatched'], 202);
    }
}
