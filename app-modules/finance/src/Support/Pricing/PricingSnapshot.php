<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Pricing;

use InvalidArgumentException;

/**
 * The provider's pricing document, frozen into a value object.
 *
 * Pixelforge publishes rates and token tables from `GET /v1/pricing` and warns
 * that rates change, so nothing in the application may hardcode them: they are
 * read from the payload (see `fromPayload()`) and carried around as one immutable
 * snapshot. Settled generations keep the rates that came back with them, so this
 * object is only ever used for estimates of work not yet submitted.
 *
 * Token counting rules come from the same document, which means the estimate can
 * never disagree with the provider about *how* tokens are counted - only about how
 * many the model happened to think for.
 */
final readonly class PricingSnapshot
{
    /**
     * The unit the pricing endpoint is documented to return, and the only one
     * TokenPricer can multiply against.
     */
    public const UNIT_PER_1M_TOKENS = 'per_1m_tokens';

    /**
     * @param  array<string, string>  $rates  USD per 1M tokens, keyed like the provider's usage object
     * @param  array<string, array<string, int>>  $output  quality => size => exact output tokens
     * @param  array<string, array{min: int, max: int}>  $reasoning  quality => reasoning token range
     */
    public function __construct(
        public array $rates,
        public int $charactersPerTextToken = 4,
        public float $textTokenVariance = 0.15,
        public int $perReferenceImage = 765,
        public array $output = [],
        public array $reasoning = [],
    ) {
        if ($rates === []) {
            throw new InvalidArgumentException('A pricing snapshot must carry the provider rates.');
        }

        if ($output === []) {
            throw new InvalidArgumentException('A pricing snapshot must carry the output token table.');
        }

        if ($reasoning === []) {
            throw new InvalidArgumentException('A pricing snapshot must carry the reasoning token ranges.');
        }

        if ($charactersPerTextToken < 1) {
            throw new InvalidArgumentException('The characters-per-token rule must be at least 1.');
        }

        if ($perReferenceImage < 0) {
            throw new InvalidArgumentException('A reference image cannot bill a negative number of tokens.');
        }

        if ($textTokenVariance < 0 || $textTokenVariance > 1) {
            throw new InvalidArgumentException("Text token variance [{$textTokenVariance}] is not a fraction between 0 and 1.");
        }
    }

    /**
     * Reads the document exactly as `GET /v1/pricing` returns it.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(array $payload): self
    {
        $unit = $payload['unit'] ?? self::UNIT_PER_1M_TOKENS;

        if (! is_string($unit) || $unit !== self::UNIT_PER_1M_TOKENS) {
            throw new InvalidArgumentException(
                'A pricing snapshot can only be built from ' . self::UNIT_PER_1M_TOKENS
                . ' rates; the payload said [' . (is_scalar($unit) ? (string) $unit : gettype($unit)) . '].',
            );
        }

        /** @var array<string, mixed> $tokens */
        $tokens = is_array($payload['tokens'] ?? null) ? $payload['tokens'] : [];

        return new self(
            rates: self::normaliseRates($payload['rates'] ?? null),
            charactersPerTextToken: (int) ($tokens['characters_per_text_token'] ?? 4),
            textTokenVariance: (float) ($tokens['text_token_variance'] ?? 0.15),
            perReferenceImage: (int) ($tokens['per_reference_image'] ?? 765),
            output: self::normaliseOutputTable($tokens['output'] ?? null),
            reasoning: self::normaliseReasoningTable($tokens['reasoning'] ?? null),
        );
    }

    /**
     * Rebuilds a snapshot from its own `toArray()` form, which is what the cache
     * stores. Nothing is re-derived, so a round trip cannot change a number.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public static function fromArray(array $snapshot): self
    {
        return new self(
            rates: self::normaliseRates($snapshot['rates'] ?? null),
            charactersPerTextToken: (int) ($snapshot['characters_per_text_token'] ?? 4),
            textTokenVariance: (float) ($snapshot['text_token_variance'] ?? 0.15),
            perReferenceImage: (int) ($snapshot['per_reference_image'] ?? 765),
            output: self::normaliseOutputTable($snapshot['output'] ?? null),
            reasoning: self::normaliseReasoningTable($snapshot['reasoning'] ?? null),
        );
    }

    /**
     * The rate for one billed token type, as an exact decimal string, or null when
     * the provider does not bill that type.
     */
    public function rate(string $tokenType): ?string
    {
        return $this->rates[$tokenType] ?? null;
    }

    /**
     * Tokens billed for a prompt of $characters Unicode characters: the docs say
     * roughly one token per four characters, rounded up.
     */
    public function estimatedTextTokens(int $characters): int
    {
        if ($characters < 0) {
            throw new InvalidArgumentException('A prompt cannot have a negative length.');
        }

        // ceil(characters / charactersPerTextToken) without float division.
        return intdiv($characters + $this->charactersPerTextToken - 1, $this->charactersPerTextToken);
    }

    /**
     * The band the real text token count falls in. The provider only reveals it
     * once the generation is done, so billing needs both ends.
     *
     * @return array{min: int, max: int}
     */
    public function textTokenBounds(int $characters): array
    {
        $tokens = $this->estimatedTextTokens($characters);
        $variance = $this->varianceBasisPoints();

        return [
            'min' => intdiv($tokens * (10_000 - $variance), 10_000),
            'max' => self::divideRoundingUp($tokens * (10_000 + $variance), 10_000),
        ];
    }

    /**
     * Tokens billed for the reference images, exactly as documented: 765 each,
     * whether or not the provider ever fetches them.
     */
    public function referenceImageTokens(int $images): int
    {
        if ($images < 0) {
            throw new InvalidArgumentException('A generation cannot have a negative number of reference images.');
        }

        return $this->perReferenceImage * $images;
    }

    /**
     * The exact output token count for a quality/size pair.
     */
    public function outputTokens(string $quality, string $size): int
    {
        $tokens = $this->output[$quality][$size] ?? null;

        if ($tokens === null) {
            throw new InvalidArgumentException("The pricing table has no output token count for [{$quality}] / [{$size}].");
        }

        return $tokens;
    }

    /**
     * The reasoning token band a quality can use.
     *
     * @return array{min: int, max: int}
     */
    public function reasoningBounds(string $quality): array
    {
        $bounds = $this->reasoning[$quality] ?? null;

        if ($bounds === null) {
            throw new InvalidArgumentException("The pricing table has no reasoning range for [{$quality}].");
        }

        return $bounds;
    }

    /**
     * The cache/serialisation form. Deliberately the same shape `fromArray()` reads.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'rates' => $this->rates,
            'characters_per_text_token' => $this->charactersPerTextToken,
            'text_token_variance' => $this->textTokenVariance,
            'per_reference_image' => $this->perReferenceImage,
            'output' => $this->output,
            'reasoning' => $this->reasoning,
        ];
    }

    /**
     * Variance as integer basis points, so bounds are integer arithmetic: 0.15
     * becomes 1500 and a token count is multiplied by 8500 or 11500 then divided
     * by 10000. Floats cannot represent 0.85, and this is money-adjacent math.
     */
    private function varianceBasisPoints(): int
    {
        return (int) round($this->textTokenVariance * 10_000);
    }

    /**
     * @return array<string, string>
     */
    private static function normaliseRates(mixed $rates): array
    {
        if (! is_array($rates) || $rates === []) {
            throw new InvalidArgumentException('The pricing payload has no rates.');
        }

        $normalised = [];

        foreach ($rates as $tokenType => $rate) {
            $normalised[(string) $tokenType] = self::normaliseRate($rate, (string) $tokenType);
        }

        return $normalised;
    }

    private static function normaliseRate(mixed $rate, string $tokenType): string
    {
        if (is_string($rate)) {
            $value = trim($rate);

            if ($value === '' || ! is_numeric($value)) {
                throw new InvalidArgumentException("The rate for [{$tokenType}] is not a number: [{$rate}].");
            }

            // Published as an exact decimal string: keep it digit for digit.
            return $value;
        }

        if (is_int($rate)) {
            return number_format($rate, 2, '.', '');
        }

        if (is_float($rate)) {
            return rtrim(rtrim(sprintf('%.9f', $rate), '0'), '.');
        }

        throw new InvalidArgumentException("The rate for [{$tokenType}] is not a number.");
    }

    /**
     * @return array<string, array<string, int>>
     */
    private static function normaliseOutputTable(mixed $table): array
    {
        if (! is_array($table)) {
            return [];
        }

        $normalised = [];

        foreach ($table as $quality => $sizes) {
            if (! is_array($sizes)) {
                continue;
            }

            foreach ($sizes as $size => $tokens) {
                if (is_numeric($tokens)) {
                    $normalised[(string) $quality][(string) $size] = (int) $tokens;
                }
            }
        }

        return $normalised;
    }

    /**
     * @return array<string, array{min: int, max: int}>
     */
    private static function normaliseReasoningTable(mixed $table): array
    {
        if (! is_array($table)) {
            return [];
        }

        $normalised = [];

        foreach ($table as $quality => $bounds) {
            if (! is_array($bounds) || ! is_numeric($bounds['min'] ?? null) || ! is_numeric($bounds['max'] ?? null)) {
                continue;
            }

            $normalised[(string) $quality] = [
                'min' => (int) $bounds['min'],
                'max' => (int) $bounds['max'],
            ];
        }

        return $normalised;
    }

    private static function divideRoundingUp(int $dividend, int $divisor): int
    {
        $quotient = intdiv($dividend, $divisor);

        return $dividend % $divisor === 0 ? $quotient : $quotient + 1;
    }
}
