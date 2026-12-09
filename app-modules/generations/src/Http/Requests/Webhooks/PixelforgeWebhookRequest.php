<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Http\Requests\Webhooks;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use PromptEdit\Generations\Http\Middleware\RecordPixelforgeWebhook;
use PromptEdit\Generations\Models\GenerationWebhookEvent;
use PromptEdit\Pixelforge\DataTransferObjects\Webhooks\Event;
use PromptEdit\Pixelforge\Enums\EventType;

/**
 * What a Pixelforge delivery has to look like before this app will read it.
 *
 * Shape only. The signature is not validated here because `RecordPixelforgeWebhook` has already computed
 * it once, against the raw bytes, and stored the verdict on the row the receipt is keyed by - a rule
 * would recompute the same hmac in the same request and could only disagree with a decision already
 * written down.
 *
 * The strict half is the event id and, for anything that is not a ping, a generation object to act on.
 * The tolerant half is the type: an unlisted value in the `Pixelforge-Event-Type` header is refused,
 * because that header is what routing is read off and a new one is a provider change this code has not
 * accounted for, while a new value inside the body is merely data this app has no rule for yet and the
 * payload's own status still describes the generation honestly.
 */
final class PixelforgeWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Pixelforge authenticates deliveries with its signing secret, not with this app's users, so
        // there is no policy here to consult - only whether the request is a webhook at all.
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $namesAGeneration = [Rule::requiredIf(fn (): bool => ! $this->isPing())];

        return [
            'id' => ['required', 'string', 'max:64'],
            'type' => ['required', 'string', 'max:64'],
            // Documented as `event` on every delivery, but nothing routes off it: a provider that
            // renamed the field should cost us a log line, not a generation.
            'object' => ['nullable', 'string', 'max:64'],
            'data' => ['required', 'array'],
            'data.object' => [...$namesAGeneration, 'nullable', 'array'],
            'data.object.id' => [...$namesAGeneration, 'nullable', 'string', 'max:64'],
        ];
    }

    /**
     * The two headers that have to agree with the body rather than merely be well formed.
     */
    protected function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $type = $this->headerString('Pixelforge-Event-Type');

            if (filled($type) && blank(EventType::tryFromProvider($type))) {
                $validator->errors()->add(
                    key: 'Pixelforge-Event-Type',
                    message: "Unknown Pixelforge event type [{$type}].",
                );
            }

            $eventId = $this->headerString('Pixelforge-Event-Id');
            $bodyId = is_string($this->json('id')) ? $this->json('id') : null;

            if (filled($eventId) && filled($bodyId) && $eventId !== $bodyId) {
                $validator->errors()->add(
                    key: 'Pixelforge-Event-Id',
                    message: 'The event id header and the delivered payload disagree, so the delivery cannot be keyed on either.',
                );
            }
        });
    }

    /**
     * The receipt the middleware wrote for this delivery, or null when there was no event id to write
     * one against.
     */
    public function receipt(): ?GenerationWebhookEvent
    {
        $receipt = $this->attributes->get(RecordPixelforgeWebhook::RECEIPT);

        return $receipt instanceof GenerationWebhookEvent ? $receipt : null;
    }

    /**
     * The parsed event, or null if the payload named a generation this code cannot read.
     */
    public function event(): ?Event
    {
        $event = $this->attributes->get(RecordPixelforgeWebhook::EVENT);

        return $event instanceof Event ? $event : null;
    }

    public function eventType(): ?EventType
    {
        $body = $this->json('type');

        $type = EventType::tryFromProvider(
            $this->headerString('Pixelforge-Event-Type'),
        );

        if ($type instanceof EventType) {
            return $type;
        }

        return EventType::tryFromProvider(is_string($body) ? $body : null);
    }

    public function isPing(): bool
    {
        return $this->eventType()?->is(EventType::Ping) ?? false;
    }

    public function providerGenerationId(): ?string
    {
        $id = $this->json('data.object.id');

        return is_string($id) && filled($id) ? $id : null;
    }

    /**
     * A header read as the text it is, with an absent or empty one collapsed to null so that "the
     * provider did not say" and "the provider said something this app does not know" stay different.
     */
    private function headerString(string $name): ?string
    {
        $value = $this->header($name);

        return is_string($value) && filled($value) ? $value : null;
    }
}
