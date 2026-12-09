<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\DataTransferObjects;

use PromptEdit\Finance\Support\Pricing\PricingSnapshot;

/**
 * The `GET /v1/pricing` document, kept exactly as published.
 *
 * The documentation warns that rates change, so nothing in the application may hardcode
 * them and nothing may quietly reshape them either: this is the transport, and
 * `toSnapshot()` is the single point where the provider's document becomes PromptEdit's
 * price list. The unit check that protects the money math lives in the snapshot, so a
 * provider that ever switches to per-1k tokens fails loudly instead of pricing at a
 * thousandth of the real cost.
 */
final readonly class PixelforgePriceTable
{
    /**
     * @param  array<string, string>  $rates  USD per 1M tokens, keyed like the usage object
     * @param  array<string, mixed>  $tokens  the provider's token counting rules
     */
    private function __construct(
        public string $object,
        public string $currency,
        public string $unit,
        public array $rates,
        public array $tokens,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(array $payload): self
    {
        return new self(
            object: is_string($payload['object'] ?? null) ? $payload['object'] : 'pricing',
            currency: is_string($payload['currency'] ?? null) ? $payload['currency'] : 'usd',
            unit: is_string($payload['unit'] ?? null) ? $payload['unit'] : PricingSnapshot::UNIT_PER_1M_TOKENS,
            rates: self::stringMap($payload['rates'] ?? null),
            tokens: is_array($payload['tokens'] ?? null) ? $payload['tokens'] : [],
        );
    }

    /**
     * Hand the price list to the money module.
     */
    public function toSnapshot(): PricingSnapshot
    {
        return PricingSnapshot::fromPayload($this->toArray());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'object' => $this->object,
            'currency' => $this->currency,
            'unit' => $this->unit,
            'rates' => $this->rates,
            'tokens' => $this->tokens,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value): array
    {
        $rates = [];

        foreach ((array) $value as $type => $rate) {
            if (is_scalar($rate)) {
                $rates[(string) $type] = (string) $rate;
            }
        }

        return $rates;
    }
}
