<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Finance\Support\Pricing\PriceEstimator;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;
use PromptEdit\Generations\Enums\GenerationSource;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Jobs\SubmitGenerationToProvider;
use PromptEdit\Generations\Models\Generation;

/**
 * Commits the user's money to a picture that does not exist yet.
 *
 * This is the only place in the module that spends credits it has not been allowed to spend, and the
 * only place a new generation row is born. Everything that could make that promise wrong is therefore
 * settled before the first write: the prompt, the reference images and the price. A row left behind by
 * a refused submission would hold credits forever - nothing else in the system releases a generation
 * the provider never accepted, because there is no provider generation to reconcile it against.
 *
 * The hold is the estimate's *worst* case, not its expected case, and the settle path later gives the
 * difference back. Rounding the other way round would mean a user who was quoted $0.47 paying $0.53.
 *
 * Money and row are written in one transaction, and the queue job is dispatched after that transaction
 * commits, so a worker can never be handed a generation that a rollback has already forgotten.
 */
final class SubmitGeneration
{
    public function __construct(
        private readonly PriceEstimator $estimator,
        private readonly HoldCredits $holdCredits,
    ) {}

    /**
     * @param  list<string>  $referenceImageUrls
     *
     * @throws InsufficientCredits the user cannot cover the worst case this generation could cost
     * @throws InvalidArgumentException the request could not have been billed correctly
     */
    public function __invoke(
        User $user,
        string $prompt,
        GenerationSize $size,
        GenerationQuality $quality,
        array $referenceImageUrls = [],
        GenerationSource $source = GenerationSource::Form,
    ): Generation {
        $prompt = trim($prompt);

        if (blank($prompt)) {
            throw new InvalidArgumentException('Pixelforge needs a prompt before credits can be held for an image.');
        }

        $references = $this->references($referenceImageUrls);
        $provider = (string) config('generations.provider');
        $model = self::model($provider);

        // Priced outside the transaction on purpose: an estimate never writes, and holding a database
        // transaction open across the pricing snapshot's cache read buys nothing but lock contention.
        $estimate = $this->estimator->estimate(
            prompt: $prompt,
            size: $size->value,
            quality: $quality->value,
            referenceImages: count($references),
        );

        return DB::transaction(function () use (
            $user,
            $prompt,
            $size,
            $quality,
            $source,
            $references,
            $estimate,
            $provider,
            $model,
        ): Generation {
            $uuid = (string) Str::uuid();

            $generation = Generation::query()->create([
                'uuid' => $uuid,
                'user_id' => $user->getKey(),
                'provider' => $provider,
                'model' => $model,
                'provider_generation_id' => null,
                'idempotency_key' => (string) Str::uuid(),
                'status' => GenerationStatus::Submitting,
                'source' => $source,
                'prompt' => $prompt,
                'size' => $size,
                'quality' => $quality,
                'reference_images' => $references,
                'metadata' => [],
                'estimated_provider_cost_nanodollars' => NanoMoney::of($estimate->providerCostNanodollars),
                'estimated_charged_cents' => $estimate->chargedCents,
                'max_charged_cents' => $estimate->maxChargedCents,
            ]);

            $held = ($this->holdCredits)(
                user: $user,
                amountCents: $estimate->maxChargedCents,
                idempotencyKey: "{$uuid}:hold",
                generationId: (int) $generation->getKey(),
            );

            // Recorded as what actually moved rather than as what was asked for: below one cent finance
            // declines to write anything at all, and a row claiming a hold that never happened would be
            // released as money later.
            $generation->forceFill([
                'hold_cents' => blank($held) ? 0 : $estimate->maxChargedCents,
            ])->save();

            SubmitGenerationToProvider::dispatch($generation)->afterCommit();

            return $generation;
        });
    }

    /**
     * The reference images, checked against what the provider will actually accept and bill.
     *
     * Pixelforge fetches these itself and charges 765 input-image tokens per image, so both failures
     * below are billing failures: an attachment it cannot fetch would be paid for and ignored, and a
     * longer list than the cap would be a 422 after the hold.
     *
     * @param  list<string>  $referenceImageUrls
     * @return list<string>
     */
    private function references(array $referenceImageUrls): array
    {
        $limit = (int) config('generations.max_reference_images');

        if (count($referenceImageUrls) > $limit) {
            throw new InvalidArgumentException(
                "Pixelforge takes at most {$limit} reference images; " . count($referenceImageUrls) . ' were attached.',
            );
        }

        foreach ($referenceImageUrls as $url) {
            if (! self::isFetchable($url)) {
                throw new InvalidArgumentException(
                    'A reference image has to be an http(s) url Pixelforge can fetch; ' . $url . ' is not one.',
                );
            }
        }

        return $referenceImageUrls;
    }

    private static function isFetchable(mixed $url): bool
    {
        return is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && (str_starts_with($url, 'http://') || str_starts_with($url, 'https://'));
    }

    /**
     * The model to record on the row. The module's own setting wins, the provider block is the
     * fallback, and both are stored rather than re-read later: a user's history has to keep saying
     * what actually ran, and Pixelforge's generation object never names a model of its own.
     */
    private static function model(string $provider): string
    {
        $configured = config('generations.model') ?: config("ai.providers.{$provider}.model");

        return is_string($configured) && filled($configured) ? $configured : 'pixelforge-image-1';
    }
}
