<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\DataTransferObjects;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PromptEdit\Finance\Support\Money\NanoMoney;

/**
 * One UTC day of the provider's own billing account, or the totals row beside it.
 *
 * `GET /v1/usage` reports per-day token counts and a nine-decimal `cost_usd`. That string
 * has to survive untouched: it is the number the admin report is reconciled against, and
 * rounding it anywhere turns a drift investigation into noise. The totals row shares the
 * shape but has no date, hence the nullable one.
 */
final readonly class PixelforgeUsageDay
{
    /**
     * @param  array<string, int>  $tokens  the four billed counts, keyed like a usage object
     */
    private function __construct(
        public ?CarbonImmutable $date,
        public int $generations,
        public array $tokens,
        public NanoMoney $cost,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(array $payload): self
    {
        $cost = $payload['cost_usd'] ?? null;

        if (! is_string($cost) || ! is_numeric($cost)) {
            throw new InvalidArgumentException('A Pixelforge usage row is missing its cost_usd amount.');
        }

        return new self(
            date: isset($payload['date']) && is_string($payload['date'])
                ? CarbonImmutable::parse($payload['date'])
                : null,
            generations: (int) ($payload['generations'] ?? 0),
            tokens: [
                'input_text_tokens' => (int) ($payload['input_text_tokens'] ?? 0),
                'input_image_tokens' => (int) ($payload['input_image_tokens'] ?? 0),
                'output_tokens' => (int) ($payload['output_tokens'] ?? 0),
                'reasoning_tokens' => (int) ($payload['reasoning_tokens'] ?? 0),
            ],
            cost: NanoMoney::fromUsdString($cost),
        );
    }

    /**
     * Adds the days a report left unsummed.
     *
     * @param  list<self>  $days
     */
    public static function sum(array $days): self
    {
        $tokens = [
            'input_text_tokens' => 0,
            'input_image_tokens' => 0,
            'output_tokens' => 0,
            'reasoning_tokens' => 0,
        ];

        $generations = 0;
        $cost = NanoMoney::zero();

        foreach ($days as $day) {
            $generations += $day->generations;
            $cost = $cost->add($day->cost);

            foreach ($tokens as $type => $value) {
                $tokens[$type] = $value + $day->tokens[$type];
            }
        }

        return new self(date: null, generations: $generations, tokens: $tokens, cost: $cost);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'date' => $this->date?->format('Y-m-d'),
            'generations' => $this->generations,
            ...$this->tokens,
            'cost_usd' => $this->cost->toUsdString(9),
        ];
    }
}
