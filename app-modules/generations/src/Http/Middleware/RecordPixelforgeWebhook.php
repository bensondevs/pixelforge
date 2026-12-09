<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Http\Middleware;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PromptEdit\Generations\Enums\WebhookOutcome;
use PromptEdit\Generations\Models\GenerationWebhookEvent;
use PromptEdit\Pixelforge\DataTransferObjects\Webhooks\Event;
use PromptEdit\Pixelforge\Enums\EventType;
use PromptEdit\Pixelforge\Support\SignatureVerifier;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one place a Pixelforge delivery is authenticated, and the one place it is written down.
 *
 * Both jobs belong in front of the controller rather than inside it, and for the same reason: a request
 * that this middleware refused is still a request Pixelforge says it sent. The row is created before the
 * signature is believed and before anybody looks for a generation, so the question "did the webhook
 * arrive?" has an answer even when the answer is "three times, and we threw all of them away".
 *
 * It also runs before the FormRequest, because route middleware is the first code a delivery reaches.
 * That ordering is deliberate and it constrains this file: nothing here may trust the body, and nothing
 * here may throw. A payload this code cannot read is recorded as best it can and handed on for
 * validation to reject.
 *
 * Two deliveries produce no row at all. A `ping` names no generation and moves no money, and a table of
 * dashboard button presses is noise in what is otherwise an audit trail. A request with no event id has
 * nothing to be keyed by - the unique index on `event_id` is the dedupe, so inventing a row for it would
 * either fail or, worse, succeed and never be found again.
 */
final readonly class RecordPixelforgeWebhook
{
    /**
     * Where the receipt is handed to the rest of the request, which is the only way anything downstream
     * learns that this delivery has already been recorded.
     */
    public const string RECEIPT = 'pixelforge.webhook.receipt';

    public const string EVENT = 'pixelforge.webhook.event';

    public function __construct(private SignatureVerifier $signatures) {}

    public function handle(Request $request, Closure $next): Response
    {
        // The signature covers the bytes, so the raw body is read first and decoded only to find out
        // what the delivery is about. Decoding is not verifying: a payload that parses differently
        // after a json round trip is exactly the attack the digest is here to stop.
        $raw = $request->getContent();
        $payload = json_decode($raw, true);

        if (! is_array($payload)) {
            return $next($request);
        }

        $eventId = $payload['id'] ?? null;

        if (! is_string($eventId) || blank($eventId)) {
            return $next($request);
        }

        $type = EventType::tryFromProvider($this->header($request, 'Pixelforge-Event-Type'))
            ?? (is_string($payload['type'] ?? null) ? EventType::tryFromProvider($payload['type']) : null);

        if ($type?->is(EventType::Ping)) {
            return $next($request);
        }

        $receipt = $this->record(
            eventId: $eventId,
            // The cast is not decoration: EventType is string-backed, but getKey() is typed int|string for
            // enums in general, and this column only ever holds the provider's dotted wire name.
            type: (string) ($type?->getKey() ?? $payload['type'] ?? $this->header($request, 'Pixelforge-Event-Type')),
            attempt: $this->attempt($request),
            payload: $payload,
            signatureValid: $this->signatures->verify($this->header($request, 'Pixelforge-Signature'), $raw),
        );

        $request->attributes->set(self::RECEIPT, $receipt);
        $request->attributes->set(self::EVENT, $this->parse($payload, $type));

        return $next($request);
    }

    private function header(Request $request, string $name): string
    {
        return (string) $request->header($name);
    }

    private function attempt(Request $request): ?int
    {
        $attempt = $this->header($request, 'Pixelforge-Delivery-Attempt');

        return ctype_digit($attempt) ? (int) $attempt : null;
    }

    /**
     * The event as the provider meant it, or null when its payload describes something this code cannot
     * hold. Failing to parse is a fact about the delivery rather than a crash: the receipt is already
     * written, and the controller answers a delivery it cannot read with a retry.
     *
     * @param  array<string, mixed>  $payload
     */
    private function parse(array $payload, ?EventType $type): ?Event
    {
        try {
            return Event::fromPayload($payload, $type?->value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Write the receipt, or bring the one the unique index says we already have up to date.
     *
     * A duplicate event id is the expected shape of a retry rather than an error, so it is answered by
     * counting the attempt instead of failing the request. Nothing else may decide an event has been
     * seen: `event_id` is unique in the database precisely because a check-then-insert here would let
     * two concurrent deliveries both settle the same generation.
     *
     * @param  array<string, mixed>  $payload
     */
    private function record(string $eventId, string $type, ?int $attempt, array $payload, bool $signatureValid): ?GenerationWebhookEvent
    {
        try {
            return GenerationWebhookEvent::query()->create([
                'event_id' => $eventId,
                'type' => $type,
                'delivery_attempt' => $attempt,
                'payload' => $payload,
                'signature_valid' => $signatureValid,
                'outcome' => WebhookOutcome::Received,
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            $receipt = GenerationWebhookEvent::query()
                ->where('event_id', $eventId)
                ->first();

            if ($receipt instanceof GenerationWebhookEvent) {
                $receipt->forceFill([
                    // The highest attempt seen wins. Pixelforge says deliveries can arrive out of order,
                    // and a counter that went backwards would hide the retry this column exists to show.
                    'delivery_attempt' => blank($attempt)
                        ? $receipt->delivery_attempt
                        : max((int) $receipt->delivery_attempt, $attempt),

                    // Each attempt carries a fresh timestamp, so this attempt's verdict is the current
                    // truth about the delivery rather than the first one we happened to store.
                    'signature_valid' => $signatureValid,
                ])->save();
            }

            return $receipt;
        }
    }
}
