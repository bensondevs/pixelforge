<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Support;

/**
 * The generation payloads this module's tests need, shaped like the API reference.
 *
 * Built here rather than read from the pixelforge module's fixture files on purpose: this module's
 * contract with Pixelforge is the wire format, and a test that imported another module's fixtures
 * would pass while the API changed. The keys and value formats are the documented ones - rates as
 * USD per million tokens in strings, timestamps in Zulu, `usage` with all five counters.
 *
 * Not a *Test.php file, so the Modules suite does not collect it.
 */
final class GenerationPayload
{
    public const string PROVIDER_GENERATION_ID = 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K';

    /**
     * @var array<string, string>
     */
    public const array RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    public static function imageUrl(string $id = self::PROVIDER_GENERATION_ID): string
    {
        return "https://pixelforge.test/images/{$id}.png?expires=1762351409&signature=abc123";
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function queued(array $overrides = []): array
    {
        return self::merge([
            'status' => 'queued',
            'image_url' => null,
            'image_url_expires_at' => null,
            'usage' => null,
            'error' => null,
            'started_at' => null,
            'completed_at' => null,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function processing(array $overrides = []): array
    {
        return self::merge([
            'status' => 'processing',
            'image_url' => null,
            'image_url_expires_at' => null,
            'usage' => null,
            'error' => null,
            'started_at' => '2026-11-04T14:03:13Z',
            'completed_at' => null,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function succeeded(array $overrides = []): array
    {
        return self::merge([
            'status' => 'succeeded',
            'image_url' => self::imageUrl(),
            'image_url_expires_at' => '2026-11-05T14:03:29Z',
            'usage' => [
                'input_text_tokens' => 12,
                'input_image_tokens' => 765,
                'output_tokens' => 6_450,
                'reasoning_tokens' => 3_184,
                'total_tokens' => 10_411,
            ],
            'error' => null,
            'started_at' => '2026-11-04T14:03:13Z',
            'completed_at' => '2026-11-04T14:03:29Z',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function failed(array $overrides = []): array
    {
        return self::merge([
            'status' => 'failed',
            'image_url' => null,
            'image_url_expires_at' => null,
            'usage' => null,
            'error' => [
                'type' => 'generation_error',
                'code' => 'internal_error',
                'message' => 'Something went wrong on our side while generating. You were not charged; please retry.',
            ],
            'started_at' => '2026-11-04T15:00:02Z',
            'completed_at' => '2026-11-04T15:00:19Z',
        ], $overrides);
    }

    /**
     * The error envelope a non-2xx answer carries, so the client can map it to retry advice.
     *
     * @return array<string, array<string, string>>
     */
    public static function error(string $type, string $code, string $message): array
    {
        return ['error' => ['type' => $type, 'code' => $code, 'message' => $message]];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function merge(array $payload, array $overrides): array
    {
        return [
            'id' => self::PROVIDER_GENERATION_ID,
            'object' => 'generation',
            'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
            'metadata' => ['app_generation_uuid' => 'not-the-row'],
            'rates' => self::RATES,
            'created_at' => '2026-11-04T14:03:11Z',
            ...$payload,
            ...$overrides,
        ];
    }
}
