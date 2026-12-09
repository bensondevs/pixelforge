<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Actions;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Finance\Support\Pricing\ConfigPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\PriceEstimator;
use PromptEdit\Finance\Tests\Feature\CreditIntegrityTestCase;
use PromptEdit\Finance\Tests\Support\CreditFixture;
use PromptEdit\Generations\Actions\SubmitGeneration;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;
use PromptEdit\Generations\Enums\GenerationSource;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Jobs\SubmitGenerationToProvider;
use PromptEdit\Generations\Models\Generation;

uses(CreditIntegrityTestCase::class);

/**
 * The one place a user's money is committed, so the one place a bug is expensive.
 *
 * Submitting takes the worst-case hold the moment the row exists, which is what lets the app promise
 * a picture nobody has paid for yet. Everything that could make that promise wrong therefore has to be
 * settled *before* anything is written: the price, the reference-image count and the shape of the
 * prompt. A row that outlives a refused submission would sit holding credits forever, because nothing
 * else in the system releases a generation the provider never accepted.
 *
 * The estimate comes from finance's own `PriceEstimator` rather than a number this module remembers,
 * so the hold and the price shown on the generate page cannot drift apart.
 */
const PROMPT = 'A lighthouse on a cliff at dawn, oil painting';

beforeEach(function () {
    // Estimates otherwise go through the pixelforge pricing snapshot chain, which wants the network.
    app()->instance(ProvidesPricingSnapshot::class, new ConfigPricingSnapshot);

    Queue::fake();
});

function submit(
    User $user,
    string $prompt = PROMPT,
    GenerationSize $size = GenerationSize::Square,
    GenerationQuality $quality = GenerationQuality::Medium,
    array $references = [],
    GenerationSource $source = GenerationSource::Form,
): Generation {
    return app(SubmitGeneration::class)($user, $prompt, $size, $quality, $references, $source);
}

/**
 * @param  list<string>  $references
 * @return array{providerCostNanodollars: int, chargedCents: int, maxChargedCents: int}
 */
function estimateOf(string $prompt, GenerationSize $size, GenerationQuality $quality, array $references = []): array
{
    $estimate = app(PriceEstimator::class)->estimate($prompt, $size->value, $quality->value, count($references));

    return [
        'providerCostNanodollars' => $estimate->providerCostNanodollars,
        'chargedCents' => $estimate->chargedCents,
        'maxChargedCents' => $estimate->maxChargedCents,
    ];
}

it('writes the row, holds the worst case against it and queues the submission', function () {
    $user = $this->fundedUser(1_000);
    $estimate = estimateOf(PROMPT, GenerationSize::Square, GenerationQuality::Medium);

    $generation = submit($user);

    expect($generation->exists)->toBeTrue()
        ->and($generation->status)->toBe(GenerationStatus::Submitting)
        ->and($generation->source)->toBe(GenerationSource::Form)
        ->and($generation->user_id)->toBe($user->getKey())
        ->and($generation->prompt)->toBe(PROMPT)
        ->and($generation->uuid)->toMatch('/^[0-9a-f\-]{36}$/')
        ->and($generation->idempotency_key)->toMatch('/^[0-9a-f\-]{36}$/')
        ->and($generation->provider)->toBe('pixelforge')
        ->and($generation->model)->toBe('pixelforge-image-1')
        ->and($generation->provider_generation_id)->toBeNull()
        ->and($generation->max_charged_cents)->toBe($estimate['maxChargedCents'])
        ->and($generation->hold_cents)->toBe($estimate['maxChargedCents'])
        ->and($generation->estimated_charged_cents)->toBe($estimate['chargedCents'])
        ->and($generation->estimated_provider_cost_nanodollars?->toInt())->toBe($estimate['providerCostNanodollars']);

    expect($generation->idempotency_key)->not->toBe($generation->uuid);

    $this->assertSame(1_000 - $estimate['maxChargedCents'], CreditFixture::availableCents($user));
    $this->assertSame([
        ['top_up', 1_000],
        ['hold', -$estimate['maxChargedCents']],
    ], CreditFixture::ledger($user));

    // The key says which generation the money belongs to, so a reconcile can join a ledger row to a
    // picture without this module keeping a second table of its own.
    $this->assertSame(
        1,
        Transaction::query()
            ->where('meta->idempotency_key', "{$generation->uuid}:hold")
            ->where('meta->generation_id', $generation->getKey())
            ->count(),
    );
});

it('hands the row to the queue only once the money and the row are both committed', function () {
    $generation = submit($this->fundedUser(1_000));

    Queue::assertPushed(
        SubmitGenerationToProvider::class,
        fn (SubmitGenerationToProvider $job): bool => $job->generation->is($generation) && $job->afterCommit === true,
    );
    Queue::assertPushedOnce(SubmitGenerationToProvider::class);
});

it('prices the reference images it was given into the same hold', function () {
    $user = $this->fundedUser(1_000);
    $references = ['https://pixelforge.test/ref/fox.png', 'https://pixelforge.test/ref/cliff.png'];

    $withReferences = submit($user, references: $references);
    $without = estimateOf(PROMPT, GenerationSize::Square, GenerationQuality::Medium);
    $expected = estimateOf(PROMPT, GenerationSize::Square, GenerationQuality::Medium, $references);

    expect($withReferences->reference_images)->toBe($references)
        ->and($withReferences->max_charged_cents)->toBe($expected['maxChargedCents'])
        ->and($withReferences->hold_cents)->toBe($expected['maxChargedCents'])
        ->and($expected['maxChargedCents'])->toBeGreaterThan($without['maxChargedCents']);

    // Pixelforge bills 765 input-image tokens per reference, so two of them are not free.
    $this->assertSame(1_000 - $expected['maxChargedCents'], CreditFixture::availableCents($user));
});

it('refuses a user who cannot cover the worst case, leaving no row and no movement', function () {
    $user = $this->fundedUser(1);
    $hold = estimateOf(PROMPT, GenerationSize::Square, GenerationQuality::High)['maxChargedCents'];

    try {
        submit($user, quality: GenerationQuality::High);
        $this->fail('Expected InsufficientCredits to be thrown.');
    } catch (InsufficientCredits $exception) {
        $this->assertSame($hold, $exception->requiredCents);
        $this->assertSame(1, $exception->availableCents);
    }

    expect(Generation::count())->toBe(0);

    $this->assertSame(1, CreditFixture::availableCents($user));
    $this->assertSame([['top_up', 1]], CreditFixture::ledger($user));

    Queue::assertNothingPushed();
});

it('refuses more reference images than the provider would bill for', function () {
    $user = $this->fundedUser(1_000);

    $tooMany = array_map(fn (int $i): string => "https://pixelforge.test/ref/{$i}.png", range(1, 5));

    expect(fn () => submit($user, references: $tooMany))
        ->toThrow(InvalidArgumentException::class);

    expect(Generation::count())->toBe(0);
    $this->assertSame(1_000, CreditFixture::availableCents($user));
    Queue::assertNothingPushed();
});

it('refuses a reference image that is not a fetchable url', function () {
    // Pixelforge fetches these itself, so a path or a data uri is not a slower version of the same
    // thing - it is a generation that cannot work, billed in full.
    expect(fn () => submit($this->fundedUser(1_000), references: ['/tmp/style.png']))
        ->toThrow(InvalidArgumentException::class);

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('refuses a blank prompt before holding anything against it', function () {
    expect(fn () => submit($this->fundedUser(1_000), prompt: '   '))
        ->toThrow(InvalidArgumentException::class);

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('keeps the reason a generation existed on the row', function () {
    $generation = submit($this->fundedUser(1_000), source: GenerationSource::Retry);

    expect($generation->source)->toBe(GenerationSource::Retry)
        ->and($generation->fresh()?->source)->toBe(GenerationSource::Retry);
});
