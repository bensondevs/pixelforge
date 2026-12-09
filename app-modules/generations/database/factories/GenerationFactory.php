<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;
use PromptEdit\Generations\Enums\GenerationSource;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;

/**
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    /**
     * The rates and token counts a real generation would report, in the provider's own units: dollars
     * per million tokens. They are spelled out rather than pulled from config because a factory row has
     * to stay internally consistent - usage times rates has to equal the stored cost, or a settle test
     * would be checking arithmetic against a number that never came from anywhere.
     */
    private const RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    protected $model = Generation::class;

    /**
     * A row that exists but has not been accepted by the provider yet: held, queued nowhere, and with
     * no provider id for a webhook to match against. This is where a stuck submission lives.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'user_id' => User::factory(),
            'provider' => 'pixelforge',
            'model' => 'pixelforge-image-1',
            'provider_generation_id' => null,
            'idempotency_key' => (string) Str::uuid(),
            'status' => GenerationStatus::Submitting,
            'source' => GenerationSource::Form,
            'prompt' => 'a red fox sitting on a windowsill at dusk',
            'size' => GenerationSize::Square,
            'quality' => GenerationQuality::Medium,
            'reference_images' => [],
            'metadata' => [],
            'image_path' => null,
            'image_disk' => null,
            'image_url' => null,
            'image_url_expires_at' => null,
            'usage' => null,
            'rates' => null,
            'provider_error_code' => null,
            'provider_error_message' => null,
            'event_sequence' => 0,
            'estimated_provider_cost_nanodollars' => NanoMoney::fromUsdString('0.126000000'),
            'provider_cost_nanodollars' => null,
            'estimated_charged_cents' => 16,
            'max_charged_cents' => 16,
            'charged_cents' => null,
            'hold_cents' => 16,
            'hold_released_at' => null,
            'settled_at' => null,
            'submitted_at' => null,
            'started_at' => null,
            'completed_at' => null,
            'last_synced_at' => null,
        ];
    }

    /**
     * The provider has taken the job, so a webhook can now find the row by its own id.
     */
    public function queued(): static
    {
        return $this->state(fn (): array => [
            'status' => GenerationStatus::Queued,
            'provider_generation_id' => $this->providerGenerationId(),
            'submitted_at' => now(),
        ]);
    }

    /**
     * Finished, billed and holding a picture - the shape the settle path leaves behind.
     *
     * 24 text tokens at medium/1024x1024 (1,100 output) plus 900 reasoning tokens is $0.05537 of
     * provider cost, and a 25% markup rounded up is 7 cents against the 16 cent hold.
     */
    public function succeeded(): static
    {
        return $this->state(function (): array {
            $providerId = $this->providerGenerationId();

            return [
                'status' => GenerationStatus::Succeeded,
                'provider_generation_id' => $providerId,
                'submitted_at' => now()->subSeconds(40),
                'started_at' => now()->subSeconds(30),
                'completed_at' => now()->subSeconds(2),
                'usage' => [
                    'input_text_tokens' => 24,
                    'input_image_tokens' => 0,
                    'output_tokens' => 1_100,
                    'reasoning_tokens' => 900,
                ],
                'rates' => self::RATES,
                'provider_cost_nanodollars' => NanoMoney::fromUsdString('0.055370000'),
                'charged_cents' => 7,
                'hold_cents' => 16,
                'hold_released_at' => now(),
                'settled_at' => now(),
                'image_url' => 'https://pixelforge.test/img/' . $providerId . '.png',
                'image_url_expires_at' => now()->addDay(),
                'last_synced_at' => now(),
            ];
        });
    }

    /**
     * Finished with nothing to show for it: the hold went back, nothing was captured, and the provider
     * documented the generation as never having cost anything.
     */
    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => GenerationStatus::Failed,
            'provider_generation_id' => $this->providerGenerationId(),
            'submitted_at' => now()->subSeconds(20),
            'started_at' => now()->subSeconds(15),
            'completed_at' => now()->subSeconds(10),
            'provider_error_code' => 'moderation_blocked',
            'provider_error_message' => 'This prompt was refused by our safety systems.',
            'usage' => [
                'input_text_tokens' => 0,
                'input_image_tokens' => 0,
                'output_tokens' => 0,
                'reasoning_tokens' => 0,
            ],
            'rates' => self::RATES,
            'provider_cost_nanodollars' => NanoMoney::zero(),
            'charged_cents' => null,
            'hold_cents' => 16,
            'hold_released_at' => now(),
            'settled_at' => now(),
            'last_synced_at' => now(),
        ]);
    }

    private function providerGenerationId(): string
    {
        return 'gen_' . Str::lower(Str::random(20));
    }
}
