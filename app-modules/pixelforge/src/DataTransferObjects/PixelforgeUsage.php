<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\DataTransferObjects;

use Laravel\Ai\Responses\Data\ImageUsage;

/**
 * The five token counters a finished generation reports, in the provider's spelling.
 *
 * Two consumers read these numbers and they disagree on vocabulary: billing multiplies
 * each kind by its own dollars-per-1M rate, so it needs the provider's keys verbatim to
 * reconcile against GET /v1/usage; the AI SDK only reports input / output / reasoning
 * buckets. This object is the single place allowed to translate between the two, which
 * keeps pricing independent of how the SDK happens to name its counters.
 */
final readonly class PixelforgeUsage
{
    private function __construct(
        public int $inputTextTokens,
        public int $inputImageTokens,
        public int $outputTokens,
        public int $reasoningTokens,
        public int $totalTokens,
    ) {}

    /**
     * @param  array<string, mixed>|null  $payload
     */
    public static function fromArray(?array $payload): ?self
    {
        if ($payload === null) {
            return null;
        }

        $inputText = self::count($payload['input_text_tokens'] ?? null);
        $inputImage = self::count($payload['input_image_tokens'] ?? null);
        $output = self::count($payload['output_tokens'] ?? null);
        $reasoning = self::count($payload['reasoning_tokens'] ?? null);

        // The provider always reports the total, but a payload that predates a field
        // must still sum to what GET /v1/usage will bill, so it is derived when absent.
        $total = self::count($payload['total_tokens'] ?? null);

        return new self(
            inputTextTokens: $inputText,
            inputImageTokens: $inputImage,
            outputTokens: $output,
            reasoningTokens: $reasoning,
            totalTokens: $total > 0 ? $total : $inputText + $inputImage + $output + $reasoning,
        );
    }

    /**
     * The provider's own usage object, keyed exactly like a generation payload so
     * TokenPricer can price it without knowing this class exists.
     *
     * @return array{input_text_tokens: int, input_image_tokens: int, output_tokens: int, reasoning_tokens: int, total_tokens: int}
     */
    public function toArray(): array
    {
        return [
            'input_text_tokens' => $this->inputTextTokens,
            'input_image_tokens' => $this->inputImageTokens,
            'output_tokens' => $this->outputTokens,
            'reasoning_tokens' => $this->reasoningTokens,
            'total_tokens' => $this->totalTokens,
        ];
    }

    /**
     * The same counts in the SDK's buckets, for the AI events and `ImageResponse`.
     *
     * `imageInputTokens` is a subset of `inputTokens` by definition, so input is text plus
     * image. Image output is deliberately left unreported: Pixelforge's `output_tokens`
     * already is the whole billed output, and claiming it a second time would make an
     * SDK-side cost estimate count the picture twice.
     */
    public function toImageUsage(): ImageUsage
    {
        return new ImageUsage(
            inputTokens: $this->inputTextTokens + $this->inputImageTokens,
            outputTokens: $this->outputTokens,
            reasoningTokens: $this->reasoningTokens,
            imageInputTokens: $this->inputImageTokens,
        );
    }

    private static function count(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
