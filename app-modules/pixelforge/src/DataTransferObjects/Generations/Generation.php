<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\DataTransferObjects\Generations;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Finance\Support\Pricing\TokenPricer;
use PromptEdit\Pixelforge\DataTransferObjects\Usage\Usage;
use PromptEdit\Pixelforge\Enums\PixelforgeGenerationStatus;

/**
 * A Pixelforge generation object, read once so nothing downstream digs into raw arrays.
 *
 * This is the provider's whole story about one image: what happened (status), what it
 * cost (its own usage multiplied by the rates it shipped with), and when. Carrying the
 * rates inside the object is the point - the documentation states that a generation is
 * billed at the rates returned with it, so a settled cost stays correct even after the
 * published price list changes, and reconciliation never needs to guess what was charged.
 *
 * Everything is parsed from the wire format and writes back out identically
 * (`toResponseArray()`), which is what lets the same payload be stored, replayed in
 * tests and diffed against a webhook delivery without reformatting it in between.
 */
final readonly class Generation
{
    /**
     * @param  list<string>  $referenceImages
     * @param  array<string, mixed>  $metadata
     * @param  array<string, string>  $rates
     */
    private function __construct(
        public string $id,
        public PixelforgeGenerationStatus $status,
        public ?string $prompt,
        public ?string $size,
        public ?string $quality,
        public array $referenceImages,
        public array $metadata,
        public ?string $imageUrl,
        public ?CarbonImmutable $imageUrlExpiresAt,
        public ?Usage $usage,
        public array $rates,
        public ?GenerationError $error,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $completedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromResponse(array $payload): self
    {
        $id = $payload['id'] ?? null;

        if (! is_string($id) || blank($id)) {
            throw new InvalidArgumentException('A Pixelforge generation payload is missing its id.');
        }

        // The status decides whether a wait loop stops and whether money is owed, so an
        // undocumented value has to stop here rather than become somebody's default.
        $status = PixelforgeGenerationStatus::fromProvider(
            is_string($payload['status'] ?? null) ? $payload['status'] : '',
        );

        $rates = $payload['rates'] ?? null;

        if (! is_array($rates) || blank($rates)) {
            throw new InvalidArgumentException(
                "Pixelforge generation [{$id}] carries no rates, so its cost could only be guessed.",
            );
        }

        return new self(
            id: $id,
            status: $status,
            prompt: self::stringOrNull($payload['prompt'] ?? null),
            size: self::stringOrNull($payload['size'] ?? null),
            quality: self::stringOrNull($payload['quality'] ?? null),
            referenceImages: self::stringList($payload['reference_images'] ?? null),
            metadata: self::associative($payload['metadata'] ?? null),
            imageUrl: self::stringOrNull($payload['image_url'] ?? null),
            imageUrlExpiresAt: self::timestamp($payload['image_url_expires_at'] ?? null),
            usage: Usage::fromArray(
                is_array($payload['usage'] ?? null) ? $payload['usage'] : null,
            ),
            rates: self::rateList($rates),
            error: GenerationError::fromArray(
                is_array($payload['error'] ?? null) ? $payload['error'] : null,
            ),
            createdAt: self::timestamp($payload['created_at'] ?? null),
            startedAt: self::timestamp($payload['started_at'] ?? null),
            completedAt: self::timestamp($payload['completed_at'] ?? null),
        );
    }

    /**
     * Digs the generation out of an event webhook body (`data.object`).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function fromEvent(array $payload): self
    {
        $object = $payload['data']['object'] ?? null;

        if (! is_array($object)) {
            throw new InvalidArgumentException('A Pixelforge event payload carries no generation object.');
        }

        return self::fromResponse($object);
    }

    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }

    public function succeeded(): bool
    {
        return $this->status->is(PixelforgeGenerationStatus::Succeeded);
    }

    public function failed(): bool
    {
        return $this->status->is(PixelforgeGenerationStatus::Failed);
    }

    /**
     * What this generation cost, priced at the rates that came back with it.
     *
     * A running or failed generation has no usage yet, which is exactly zero rather than
     * an error: the docs state a failed generation is not charged.
     */
    public function cost(): NanoMoney
    {
        return NanoMoney::of(
            TokenPricer::totalNanodollars($this->usage?->toArray() ?? [], $this->rates),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toResponseArray(): array
    {
        return [
            'id' => $this->id,
            'object' => 'generation',
            'status' => $this->status->value,
            'prompt' => $this->prompt,
            'size' => $this->size,
            'quality' => $this->quality,
            'reference_images' => $this->referenceImages,
            'metadata' => $this->metadata,
            'image_url' => $this->imageUrl,
            'image_url_expires_at' => self::formatTimestamp($this->imageUrlExpiresAt),
            'usage' => $this->usage?->toArray(),
            'rates' => $this->rates,
            'error' => $this->error?->toArray(),
            'created_at' => self::formatTimestamp($this->createdAt),
            'started_at' => self::formatTimestamp($this->startedAt),
            'completed_at' => self::formatTimestamp($this->completedAt),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function rateList(mixed $value): array
    {
        $rates = [];

        foreach ((array) $value as $type => $rate) {
            if (is_scalar($rate)) {
                $rates[(string) $type] = (string) $rate;
            }
        }

        return $rates;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        $items = [];

        foreach ((array) $value as $item) {
            if (is_scalar($item)) {
                $items[] = (string) $item;
            }
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private static function associative(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_scalar($value) && filled($value) ? (string) $value : null;
    }

    private static function timestamp(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && filled($value) ? CarbonImmutable::parse($value) : null;
    }

    /**
     * Back into the Zulu form the API sent, so a stored payload still matches a fresh one.
     */
    private static function formatTimestamp(?CarbonImmutable $timestamp): ?string
    {
        return $timestamp?->timezone('UTC')->format('Y-m-d\TH:i:s\Z');
    }
}
