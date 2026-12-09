<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Laravel\Ai\Files\RemoteImage;
use PromptEdit\Finance\Casts\NanoMoneyCast;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Generations\Database\Factories\GenerationFactory;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;
use PromptEdit\Generations\Enums\GenerationSource;
use PromptEdit\Generations\Enums\GenerationStatus;

/**
 * One image this app asked Pixelforge to make, from the hold that paid for it to the copy we stored.
 *
 * The row is written by several callers that never coordinate - the queued submit job, the SDK's wait
 * loop, a webhook that may arrive first and the stale-sync command - which is why almost every column
 * here is a fact about the past rather than a cache of something computable: whether money moved, when
 * the provider said it started, which idempotency key covered the hold. Anything a caller could get
 * wrong by asking at the wrong moment is stored instead.
 *
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property string $provider
 * @property string $model
 * @property string|null $provider_generation_id
 * @property string $idempotency_key
 * @property GenerationStatus $status
 * @property GenerationSource $source
 * @property string $prompt
 * @property GenerationSize $size
 * @property GenerationQuality $quality
 * @property list<mixed>|null $reference_images
 * @property array<string, mixed>|null $metadata
 * @property string|null $image_path
 * @property string|null $image_disk
 * @property string|null $image_url
 * @property Carbon|null $image_url_expires_at
 * @property array<string, int>|null $usage
 * @property array<string, string>|null $rates
 * @property string|null $provider_error_code
 * @property string|null $provider_error_message
 * @property int $event_sequence
 * @property NanoMoney|null $estimated_provider_cost_nanodollars
 * @property NanoMoney|null $provider_cost_nanodollars
 * @property int|null $estimated_charged_cents
 * @property int|null $max_charged_cents
 * @property int|null $charged_cents
 * @property int|null $hold_cents
 * @property Carbon|null $hold_released_at
 * @property Carbon|null $settled_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read \Illuminate\Database\Eloquent\Collection<int, GenerationWebhookEvent> $webhookEvents
 */
#[UseFactory(GenerationFactory::class)]
#[Fillable([
    'uuid',
    'user_id',
    'provider',
    'model',
    'provider_generation_id',
    'idempotency_key',
    'status',
    'source',
    'prompt',
    'size',
    'quality',
    'reference_images',
    'metadata',
    'image_path',
    'image_disk',
    'image_url',
    'image_url_expires_at',
    'usage',
    'rates',
    'provider_error_code',
    'provider_error_message',
    'event_sequence',
    'estimated_provider_cost_nanodollars',
    'provider_cost_nanodollars',
    'estimated_charged_cents',
    'max_charged_cents',
    'charged_cents',
    'hold_cents',
    'hold_released_at',
    'settled_at',
    'submitted_at',
    'started_at',
    'completed_at',
    'last_synced_at',
])]
class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory;

    protected $table = 'generations';

    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'source' => GenerationSource::class,
            'size' => GenerationSize::class,
            'quality' => GenerationQuality::class,
            'reference_images' => 'array',
            'metadata' => 'array',
            'usage' => 'array',
            'rates' => 'array',
            'image_url_expires_at' => 'datetime',
            'event_sequence' => 'integer',
            'estimated_provider_cost_nanodollars' => NanoMoneyCast::class,
            'provider_cost_nanodollars' => NanoMoneyCast::class,
            'estimated_charged_cents' => 'integer',
            'max_charged_cents' => 'integer',
            'charged_cents' => 'integer',
            'hold_cents' => 'integer',
            'hold_released_at' => 'datetime',
            'settled_at' => 'datetime',
            'submitted_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The deliveries that moved this row, newest first, including the ones that changed nothing.
     *
     * @return HasMany<GenerationWebhookEvent, $this>
     */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(GenerationWebhookEvent::class)->latest('received_at');
    }

    /**
     * Rows that may still move - what the sync command polls and the history page marks as running.
     *
     * @param  Builder<Generation>  $query
     * @return Builder<Generation>
     */
    #[Scope]
    protected function inProgress(Builder $query): Builder
    {
        return $query->whereIn('status', GenerationStatus::inProgressValues());
    }

    /**
     * @param  Builder<Generation>  $query
     * @return Builder<Generation>
     */
    #[Scope]
    protected function terminal(Builder $query): Builder
    {
        return $query->whereIn('status', GenerationStatus::terminalValues());
    }

    /**
     * @param  Builder<Generation>  $query
     * @return Builder<Generation>
     */
    #[Scope]
    protected function ownedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->getKey());
    }

    public function isInProgress(): bool
    {
        return $this->status->isInProgress();
    }

    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }

    /**
     * The reference pictures as stored: plain urls, in the order the user attached them.
     *
     * @return list<string>
     */
    public function referenceImageUrls(): array
    {
        return array_values(array_filter(
            $this->reference_images ?? [],
            static fn (mixed $url): bool => is_string($url) && filled($url),
        ));
    }

    /**
     * The same pictures as the AI SDK wants them, ready to be attached to a pending generation.
     *
     * @return list<RemoteImage>
     */
    public function referenceImages(): array
    {
        return array_map(
            static fn (string $url): RemoteImage => new RemoteImage($url),
            $this->referenceImageUrls(),
        );
    }

    /**
     * How long a caller may wait for this generation before it has to go back to polling. Null means
     * the SDK's own default, which is what the config says when nobody has an opinion.
     */
    public function waitTimeoutSeconds(): ?int
    {
        $timeout = config('generations.wait_timeout');

        return blank($timeout) ? null : (int) $timeout;
    }
}
