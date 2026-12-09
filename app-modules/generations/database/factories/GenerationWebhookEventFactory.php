<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use PromptEdit\Generations\Enums\WebhookOutcome;
use PromptEdit\Generations\Models\GenerationWebhookEvent;

/**
 * @extends Factory<GenerationWebhookEvent>
 */
class GenerationWebhookEventFactory extends Factory
{
    protected $model = GenerationWebhookEvent::class;

    /**
     * A delivery that arrived, passed its signature check and was matched to a generation.
     *
     * The payload is the whole event body rather than a reference, because a receipt has to be
     * readable after the generation it describes is gone - and replayable, which means it needs the
     * rates the generation was billed at, since a payload without them cannot be priced.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $eventId = 'evt_' . Str::upper(Str::random(26));
        $providerId = 'gen_' . Str::lower(Str::random(20));

        return [
            'event_id' => $eventId,
            'type' => 'generation.succeeded',
            'delivery_attempt' => 1,
            'generation_id' => null,
            'payload' => [
                'id' => $eventId,
                'object' => 'event',
                'type' => 'generation.succeeded',
                'created_at' => now()->timezone('UTC')->format('Y-m-d\TH:i:s\Z'),
                'data' => [
                    'object' => [
                        'id' => $providerId,
                        'object' => 'generation',
                        'status' => 'succeeded',
                        'model' => 'pixelforge-image-1',
                        'metadata' => ['app_generation_uuid' => 'not-the-row'],
                        'rates' => [
                            'input_text_tokens' => '5.00',
                            'input_image_tokens' => '10.00',
                            'output_tokens' => '40.00',
                            'reasoning_tokens' => '12.50',
                        ],
                    ],
                ],
            ],
            'signature_valid' => true,
            'outcome' => WebhookOutcome::Received,
            'error' => null,
            'received_at' => now(),
            'applied_at' => null,
        ];
    }

    /**
     * The event the ingest path acted on, which is the only one with an applied timestamp.
     */
    public function applied(): static
    {
        return $this->state(fn (): array => [
            'outcome' => WebhookOutcome::Applied,
            'applied_at' => now(),
        ]);
    }

    /**
     * A delivery whose signature did not verify - recorded, never acted on.
     */
    public function unsigned(): static
    {
        return $this->state(fn (): array => [
            'signature_valid' => false,
            'outcome' => WebhookOutcome::Received,
            'error' => 'The Pixelforge-Signature header did not verify against the webhook secret.',
        ]);
    }

    /**
     * An event for a generation this app never recorded.
     */
    public function unmatched(): static
    {
        return $this->state(fn (): array => [
            'generation_id' => null,
            'outcome' => WebhookOutcome::Unmatched,
        ]);
    }
}
