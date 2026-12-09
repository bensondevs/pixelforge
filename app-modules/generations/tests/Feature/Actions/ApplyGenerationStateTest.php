<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Assert;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Generations\Actions\ApplyGenerationState;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Jobs\StoreGenerationImage;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Tests\Support\GenerationPayload;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation as PixelforgeGeneration;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    // A write that reaches a finish queues a copy of the picture. That job is the subject of its own
    // file; here the fake keeps it from fetching over http in a test about the row.
    Queue::fake();
});

/**
 * The single writer every caller of this module funnels through.
 *
 * Four things can hand a generation's state to the app - the queued submit job, the SDK's wait loop,
 * a webhook delivery and the stale-sync command - and they can do it in any order, more than once,
 * and without knowing about each other. So the rule lives here and nowhere else: a row may only move
 * forward, a finished row never moves at all, and every write says which provider object produced it.
 *
 * What the guard protects is money, not tidiness. A replayed `succeeded` that wrote again would
 * settle a second time, and a late `processing` that overwrote a `succeeded` would hand the user back
 * the credits they had already spent.
 */
function applied(Generation $generation, array $payload): bool
{
    return app(ApplyGenerationState::class)($generation, PixelforgeGeneration::fromResponse($payload));
}

it('writes the provider answer onto the row it was held for', function () {
    $generation = Generation::factory()->queued()->create(['provider_generation_id' => null]);

    expect(applied($generation, GenerationPayload::succeeded([
        'metadata' => ['app_generation_uuid' => $generation->uuid],
    ])))->toBeTrue();

    $fresh = $generation->fresh();

    expect($fresh->status)->toBe(GenerationStatus::Succeeded)
        ->and($fresh->provider_generation_id)->toBe(GenerationPayload::PROVIDER_GENERATION_ID)
        ->and($fresh->image_url)->toBe(GenerationPayload::imageUrl())
        ->and($fresh->usage)->toBe(GenerationPayload::succeeded()['usage'])
        ->and($fresh->rates)->toBe(GenerationPayload::RATES)
        ->and($fresh->provider_error_code)->toBeNull()
        ->and($fresh->event_sequence)->toBe(1)
        ->and($fresh->last_synced_at)->not->toBeNull();

    // The provider's own clock, not ours: a history page has to say when the picture was made even
    // if this app only learnt about it hours later.
    Assert::assertSame(
        CarbonImmutable::parse('2026-11-04T14:03:11Z')->getTimestamp(),
        $fresh->submitted_at?->getTimestamp(),
    );
    Assert::assertSame(
        CarbonImmutable::parse('2026-11-04T14:03:29Z')->getTimestamp(),
        $fresh->completed_at?->getTimestamp(),
    );
});

it('keeps the expiry the provider sent so the presenter can tell a dead link from a missing one', function () {
    $generation = Generation::factory()->queued()->create();

    applied($generation, GenerationPayload::succeeded([
        'image_url_expires_at' => '2030-01-01T00:00:00Z',
        'metadata' => ['app_generation_uuid' => $generation->uuid],
    ]));

    expect($generation->fresh()?->image_url_expires_at?->getTimestamp())
        ->toBe(CarbonImmutable::parse('2030-01-01T00:00:00Z')->getTimestamp());
});

it('refuses to move a finished generation, even when the answer says the same thing', function () {
    $generation = Generation::factory()->succeeded()->create([
        'provider_generation_id' => GenerationPayload::PROVIDER_GENERATION_ID,
        'image_path' => 'generations/stored.png',
        'image_disk' => 'public',
        'provider_cost_nanodollars' => NanoMoney::fromUsdString('0.360000000'),
        'charged_cents' => 45,
    ]);

    $before = $generation->fresh()?->toArray();

    // A duplicate delivery is not a new fact. Saying false is what keeps the settle path from
    // running twice against the same generation.
    expect(applied($generation, GenerationPayload::succeeded()))->toBeFalse()
        ->and(applied($generation, GenerationPayload::failed()))->toBeFalse()
        ->and(applied($generation, GenerationPayload::processing()))->toBeFalse();

    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->event_sequence)->toBe($before['event_sequence'])
        ->and($generation->charged_cents)->toBe(45)
        ->and($generation->provider_error_code)->toBe($before['provider_error_code']);
});

it('refuses a state that is behind the one it already holds', function () {
    $generation = Generation::factory()->create(['status' => GenerationStatus::Processing]);

    expect(applied($generation, GenerationPayload::queued()))->toBeFalse();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Processing)
        ->and($generation->fresh()?->event_sequence)->toBe(0);
});

it('counts every write that moves a running generation forward', function () {
    $generation = Generation::factory()->create();

    expect(applied($generation, GenerationPayload::processing()))->toBeTrue()
        ->and(applied($generation, GenerationPayload::processing()))->toBeTrue()
        ->and(applied($generation, GenerationPayload::succeeded()))->toBeTrue();

    // A webhook and a poll can report the same running state twice; the counter is what lets a later
    // viewer tell "written three times" from "written once", because the provider sends no updated_at.
    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->fresh()?->event_sequence)->toBe(3);
});

it('reads the row as the database holds it rather than as the caller remembers it', function () {
    $generation = Generation::factory()->queued()->create();

    // Somebody else settled it while this caller was holding a stale model - the only race that
    // matters, because the loser would otherwise release a hold that was already captured.
    Generation::query()
        ->whereKey($generation->getKey())
        ->update(['status' => GenerationStatus::Succeeded->value, 'settled_at' => now()]);

    expect(applied($generation, GenerationPayload::processing()))->toBeFalse();

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Succeeded)
        ->and($fresh?->usage)->toBeNull();
});

it('settles the money the moment a generation reaches its finish', function () {
    $generation = Generation::factory()->queued()->create(['hold_cents' => 16]);

    applied($generation, GenerationPayload::succeeded([
        'metadata' => ['app_generation_uuid' => $generation->uuid],
    ]));

    $fresh = $generation->fresh();

    // Writing the state and settling it are one decision: a row that says succeeded but was never
    // billed is a row the reconciliation job has to guess about, and guessing about money is the
    // thing this module exists to avoid.
    expect($fresh?->settled_at)->not->toBeNull()
        ->and($fresh?->hold_released_at)->not->toBeNull()
        ->and($fresh?->charged_cents)->toBe(39)
        ->and($fresh?->provider_cost_nanodollars?->toUsdString(9))->toBe('0.305510000')
        // The counter still counts provider writes, not the bookkeeping that follows one.
        ->and($fresh?->event_sequence)->toBe(1);

    Queue::assertPushed(StoreGenerationImage::class);
});

it('leaves the money alone while a generation is still running', function () {
    $generation = Generation::factory()->queued()->create(['hold_cents' => 16]);

    applied($generation, GenerationPayload::processing([
        'metadata' => ['app_generation_uuid' => $generation->uuid],
    ]));

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Processing)
        ->and($fresh?->settled_at)->toBeNull()
        ->and($fresh?->charged_cents)->toBeNull()
        ->and($fresh?->hold_released_at)->toBeNull();

    Queue::assertNotPushed(StoreGenerationImage::class);
});

it('records the failure the provider reported and charges nothing for it', function () {
    $generation = Generation::factory()->queued()->create();

    expect(applied($generation, GenerationPayload::failed([
        'metadata' => ['app_generation_uuid' => $generation->uuid],
    ])))->toBeTrue();

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Failed)
        ->and($fresh?->provider_error_code)->toBe('internal_error')
        ->and($fresh?->provider_error_message)->toContain('You were not charged')
        ->and($fresh?->usage)->toBeNull()
        ->and($fresh?->rates)->toBe(GenerationPayload::RATES)
        ->and($fresh?->image_url)->toBeNull()
        ->and($fresh?->completed_at?->getTimestamp())
        ->toBe(CarbonImmutable::parse('2026-11-04T15:00:19Z')->getTimestamp());
});
