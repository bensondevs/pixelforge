<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use PromptEdit\Generations\Database\Factories\GenerationWebhookEventFactory;
use PromptEdit\Generations\Enums\WebhookOutcome;

/**
 * One delivery from Pixelforge, kept whether or not it did anything.
 *
 * This is the module's evidence file: the row is written by the middleware before the signature is
 * checked or the generation is matched, so an event that was rejected, ignored as stale, or never
 * connected to a generation still has a record that says so and why. Without that, "the webhook never
 * arrived" and "the webhook arrived and we dropped it" are indistinguishable - and only one of them is
 * a provider problem.
 *
 * @property int $id
 * @property string $event_id
 * @property string $type
 * @property int|null $delivery_attempt
 * @property int|null $generation_id
 * @property array<string, mixed> $payload
 * @property bool $signature_valid
 * @property WebhookOutcome $outcome
 * @property string|null $error
 * @property Carbon $received_at
 * @property Carbon|null $applied_at
 * @property-read Generation|null $generation
 */
#[UseFactory(GenerationWebhookEventFactory::class)]
#[Fillable([
    'event_id',
    'type',
    'delivery_attempt',
    'generation_id',
    'payload',
    'signature_valid',
    'outcome',
    'error',
    'received_at',
    'applied_at',
])]
class GenerationWebhookEvent extends Model
{
    /** @use HasFactory<GenerationWebhookEventFactory> */
    use HasFactory;

    protected $table = 'generation_webhook_events';

    /**
     * Deliveries are immutable receipts, so there is no updated_at to maintain.
     */
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'signature_valid' => 'boolean',
            'outcome' => WebhookOutcome::class,
            'delivery_attempt' => 'integer',
            'received_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Generation, $this>
     */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
