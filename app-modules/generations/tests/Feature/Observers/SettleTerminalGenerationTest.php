<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Observers;

use App\Models\User;
use Illuminate\Support\Facades\Queue;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Tests\Feature\CreditIntegrityTestCase;
use PromptEdit\Finance\Tests\Support\CreditFixture;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Jobs\StoreGenerationImage;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Observers\SettleTerminalGeneration;
use PromptEdit\Generations\Tests\Support\GenerationPayload;
use PromptEdit\Pixelforge\Contracts\ObservesTerminalGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation as PixelforgeGeneration;

uses(CreditIntegrityTestCase::class);

/**
 * The seam that turns "Pixelforge finished" into "the wallet was charged".
 *
 * Pixelforge calls this from its own wait loop with the generation object it just read - authoritative,
 * already priced, and available even when the HTTP body turned out to be a PNG. It is the second way a
 * generation reaches a terminal state, and the only one that works when no webhook was configured and
 * nobody polled: a picture that finished while the app was looking away still has to be billed once and
 * only once.
 *
 * Resolving the row is deliberately forgiving. The provider echoes the metadata this app sent, but a
 * generation outlives the request that made it, and the one thing that is always present is its own id.
 */
beforeEach(function () {
    Queue::fake();
});

/**
 * A held row the provider has taken but not yet finished.
 */
function waitingRow(User $user): Generation
{
    $generation = Generation::factory()->for($user, 'user')->queued()->create([
        'provider_generation_id' => GenerationPayload::PROVIDER_GENERATION_ID,
        'estimated_charged_cents' => 16,
        'max_charged_cents' => 16,
        'hold_cents' => 16,
        'charged_cents' => null,
        'provider_cost_nanodollars' => null,
        'settled_at' => null,
        'hold_released_at' => null,
    ]);

    app(HoldCredits::class)($user, 16, "{$generation->uuid}:hold", (int) $generation->getKey());

    return $generation;
}

/**
 * What Pixelforge hands the seam: a generation object, with this app's metadata echoed back or not.
 *
 * @param  array<string, mixed>  $overrides
 */
function observed(string $state, array $overrides = []): void
{
    app(ObservesTerminalGeneration::class)->observe(
        PixelforgeGeneration::fromResponse(GenerationPayload::{$state}($overrides)),
    );
}

it('settles a generation that finished while nobody was watching', function () {
    $generation = waitingRow($user = $this->fundedUser(1_000));

    observed('succeeded', ['metadata' => ['app_generation_uuid' => $generation->uuid]]);

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Succeeded)
        ->and($fresh?->charged_cents)->toBe(39)
        ->and($fresh?->settled_at)->not->toBeNull();

    $this->assertSame(961, CreditFixture::availableCents($user));
    $this->assertSame(
        [['top_up', 1_000], ['hold', -16], ['hold_release', 16], ['capture', -39]],
        CreditFixture::ledger($user),
    );
});

it('finds the row by the provider id when the payload echoes no application uuid', function () {
    $generation = waitingRow($this->fundedUser(1_000));

    observed('succeeded', ['metadata' => []]);

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->fresh()?->settled_at)->not->toBeNull();
});

it('releases the hold for a generation the provider says produced nothing', function () {
    $generation = waitingRow($user = $this->fundedUser(1_000));

    observed('failed', ['metadata' => ['app_generation_uuid' => $generation->uuid]]);

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Failed)
        ->and($fresh?->charged_cents)->toBeNull()
        ->and($fresh?->settled_at)->not->toBeNull()
        ->and($fresh?->provider_error_code)->toBe('internal_error');

    $this->assertSame(1_000, CreditFixture::availableCents($user));
    $this->assertSame([['top_up', 1_000], ['hold', -16], ['hold_release', 16]], CreditFixture::ledger($user));

    // A failure has no picture, so there is nothing worth a download.
    Queue::assertNotPushed(StoreGenerationImage::class);
});

it('takes a generation straight to its finish when the webhook beat the wait loop', function () {
    $generation = waitingRow($user = $this->fundedUser(1_000));

    // The same generation handed over twice - once by a delivery, once by the loop that was still
    // polling when it arrived. The second observer finds a terminal row and writes nothing.
    observed('processing', ['metadata' => ['app_generation_uuid' => $generation->uuid]]);
    observed('succeeded', ['metadata' => ['app_generation_uuid' => $generation->uuid]]);
    observed('succeeded', ['metadata' => ['app_generation_uuid' => $generation->uuid]]);

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Succeeded)
        ->and($fresh?->charged_cents)->toBe(39)
        ->and($fresh?->event_sequence)->toBe(2);

    $this->assertSame(961, CreditFixture::availableCents($user));
    $this->assertSame(
        [['top_up', 1_000], ['hold', -16], ['hold_release', 16], ['capture', -39]],
        CreditFixture::ledger($user),
    );
});

it('leaves a generation that has not finished for the terminal state to arrive', function () {
    $generation = waitingRow($user = $this->fundedUser(1_000));

    observed('processing', ['metadata' => ['app_generation_uuid' => $generation->uuid]]);

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Processing)
        ->and($fresh?->settled_at)->toBeNull()
        ->and($fresh?->charged_cents)->toBeNull();

    $this->assertSame(984, CreditFixture::availableCents($user));
    Queue::assertNotPushed(StoreGenerationImage::class);
});

it('says nothing about a generation this app never held', function () {
    $generation = waitingRow($user = $this->fundedUser(1_000));

    observed('succeeded', [
        'id' => 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B99',
        'metadata' => ['app_generation_uuid' => '00000000-0000-4000-8000-000000000000'],
    ]);

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Queued)
        ->and($generation->fresh()?->settled_at)->toBeNull();

    $this->assertSame(984, CreditFixture::availableCents($user));
});

it('claims the terminal seam for the whole application', function () {
    // Pixelforge only supplies a default, and it registers after this module, which is the whole reason
    // the claim survives: a generation that finishes is a money event, and money events need one owner.
    expect(app(ObservesTerminalGeneration::class))->toBeInstanceOf(SettleTerminalGeneration::class);
});
