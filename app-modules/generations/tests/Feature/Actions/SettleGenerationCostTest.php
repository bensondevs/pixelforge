<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Actions;

use App\Models\User;
use Illuminate\Support\Str;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Tests\Feature\CreditIntegrityTestCase;
use PromptEdit\Finance\Tests\Support\CreditFixture;
use PromptEdit\Generations\Actions\SettleGenerationCost;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Tests\Support\GenerationPayload;

uses(CreditIntegrityTestCase::class);

/**
 * The moment the app is allowed to spend the money it was holding.
 *
 * Everything upstream of this either reserves credits or records what Pixelforge said. This is the one
 * place that turns the provider's own numbers into a charge, so the two ways it could be wrong are both
 * worth proving: pricing from a live rate table instead of the rates frozen onto the generation would
 * bill today's prices for yesterday's work, and settling a row twice would take the money twice.
 *
 * A failed generation is settled too - with a refund rather than a charge. Leaving the hold in place
 * because there is nothing to bill would be the worse bug: the user would pay for a picture that never
 * existed until some later reconciliation noticed it.
 */

/**
 * The usage a succeeded generation reports, and the two numbers it implies at the configured markup:
 * the provider's cost, and the charge rounded up out of the user's favour.
 */
function succeededUsage(): array
{
    return GenerationPayload::succeeded()['usage'];
}

const PROVIDER_COST_USD = '0.305510000';

const CHARGED_CENTS = 39;

/**
 * A row whose hold is real money and whose provider answer is already written - the only state the
 * settle path can legitimately be handed.
 *
 * @param  array<string, int>|null  $usage
 * @param  array<string, mixed>  $overrides
 */
function unsettledRow(User $user, GenerationStatus $status, ?array $usage, array $overrides = []): Generation
{
    $generation = Generation::factory()->for($user, 'user')->create([
        'status' => $status,
        'provider_generation_id' => 'gen_' . Str::lower(Str::random(20)),
        'estimated_charged_cents' => 16,
        'max_charged_cents' => 16,
        'hold_cents' => 16,
        'usage' => $usage,
        'rates' => GenerationPayload::RATES,
        'charged_cents' => null,
        'provider_cost_nanodollars' => null,
        'settled_at' => null,
        'hold_released_at' => null,
        ...$overrides,
    ]);

    app(HoldCredits::class)($user, 16, "{$generation->uuid}:hold", (int) $generation->getKey());

    return $generation;
}

function settle(Generation $generation): void
{
    app(SettleGenerationCost::class)($generation);
}

it('bills what the generation actually cost, priced at the rates that came back with it', function () {
    $generation = unsettledRow($user = $this->fundedUser(1_000), GenerationStatus::Succeeded, succeededUsage());

    settle($generation);

    $fresh = $generation->fresh();

    expect($fresh?->provider_cost_nanodollars?->toUsdString(9))->toBe(PROVIDER_COST_USD)
        ->and($fresh?->charged_cents)->toBe(CHARGED_CENTS)
        ->and($fresh?->settled_at)->not->toBeNull()
        ->and($fresh?->hold_released_at)->not->toBeNull();

    // The hold goes back and the real cost is taken, in that order, so the ledger reads as the two
    // decisions they were rather than as one netted number nobody can reconcile against Pixelforge.
    $this->assertSame(1_000 - CHARGED_CENTS, CreditFixture::availableCents($user));
    $this->assertSame(
        [['top_up', 1_000], ['hold', -16], ['hold_release', 16], ['capture', -CHARGED_CENTS]],
        CreditFixture::ledger($user),
    );
});

it('prices from the rates frozen on the generation rather than from the price list of the day', function () {
    // The provider bills a generation at the rates it shipped with, so those are the rates the charge is
    // computed from. Moving one of them moves the charge, which it could not do if the settle path asked
    // the pricing endpoint what an output token costs now.
    $generation = unsettledRow($this->fundedUser(1_000), GenerationStatus::Succeeded, succeededUsage(), [
        'rates' => [...GenerationPayload::RATES, 'output_tokens' => '80.00'],
    ]);

    settle($generation);

    expect($generation->fresh()?->charged_cents)->toBe(71)
        ->and($generation->fresh()?->provider_cost_nanodollars?->toUsdString(9))->toBe('0.563510000');
});

it('gives the whole hold back and charges nothing for a generation that produced no image', function () {
    // The status decides, not the arithmetic: Pixelforge says a failed generation was never billed, so a
    // row that kept its usage counters through the failure still has to go back to the hold it was given.
    $generation = unsettledRow($user = $this->fundedUser(1_000), GenerationStatus::Failed, succeededUsage());

    settle($generation);

    $fresh = $generation->fresh();

    expect($fresh?->charged_cents)->toBeNull()
        ->and($fresh?->provider_cost_nanodollars?->isZero())->toBeTrue()
        ->and($fresh?->settled_at)->not->toBeNull()
        ->and($fresh?->hold_released_at)->not->toBeNull();

    $this->assertSame(1_000, CreditFixture::availableCents($user));
    $this->assertSame([['top_up', 1_000], ['hold', -16], ['hold_release', 16]], CreditFixture::ledger($user));
});

it('settles a generation once however many times the settle path is reached', function () {
    $generation = unsettledRow($user = $this->fundedUser(1_000), GenerationStatus::Succeeded, succeededUsage());

    settle($generation);

    $ledger = CreditFixture::ledger($user);
    $balance = CreditFixture::availableCents($user);

    // A webhook and a poll both hand the same finished generation over, and the queue replays either.
    settle($generation);
    settle($generation->fresh());

    expect(CreditFixture::ledger($user))->toBe($ledger)
        ->and(CreditFixture::availableCents($user))->toBe($balance)
        ->and($generation->fresh()?->charged_cents)->toBe(CHARGED_CENTS);
});

it('leaves a generation somebody else already settled exactly as it is', function () {
    $generation = unsettledRow($user = $this->fundedUser(1_000), GenerationStatus::Succeeded, succeededUsage());

    settle($generation);

    $charged = (int) $generation->fresh()?->charged_cents;
    $ledger = CreditFixture::ledger($user);

    // The guard is the settled timestamp rather than the idempotency keys alone, because a row written
    // by an earlier release of this app can be settled while its ledger entries carry a different shape.
    Generation::query()->whereKey($generation->getKey())->update(['provider_cost_nanodollars' => null]);

    settle($generation->fresh());

    expect($generation->fresh()?->charged_cents)->toBe($charged)
        ->and(CreditFixture::ledger($user))->toBe($ledger);
});

it('takes the real cost even when it overran the hold the user was quoted', function () {
    $generation = unsettledRow($user = $this->fundedUser(1_000), GenerationStatus::Succeeded, [
        'input_text_tokens' => 12,
        'input_image_tokens' => 765,
        'output_tokens' => 6_450,
        'reasoning_tokens' => 3_184,
    ]);

    // Rounding the charge down to the hold would be a pricing lie: the provider billed us for the
    // tokens it used, so the user pays for them and the admin report shows the account dipped.
    settle($generation);

    expect($generation->fresh()?->charged_cents)->toBe(CHARGED_CENTS)
        ->and($generation->fresh()?->charged_cents)->toBeGreaterThan((int) $generation->hold_cents)
        ->and(CreditFixture::availableCents($user))->toBe(1_000 - CHARGED_CENTS);
});

it('refuses to invent a price for a generation that came back with no counters', function () {
    // Pixelforge says the picture is finished but shipped no usage and no rates. Billing nothing would
    // be a decision the evidence does not support, and `settled_at` would make it permanent - the row
    // would be free forever and reconciliation would never look again. So the hold goes back, no money
    // is claimed, and the row stays visibly unsettled.
    $noUsage = unsettledRow($user = $this->fundedUser(1_000), GenerationStatus::Succeeded, null);

    settle($noUsage);

    $fresh = $noUsage->fresh();

    expect($fresh?->charged_cents)->toBeNull()
        ->and($fresh?->provider_cost_nanodollars)->toBeNull()
        ->and($fresh?->settled_at)->toBeNull()
        ->and($fresh?->hold_released_at)->not->toBeNull();

    $this->assertSame(1_000, CreditFixture::availableCents($user));
    $this->assertSame([['top_up', 1_000], ['hold', -16], ['hold_release', 16]], CreditFixture::ledger($user));

    // The rates are the other half of the arithmetic, and their absence says the same thing.
    $noRates = unsettledRow($this->fundedUser(1_000), GenerationStatus::Succeeded, succeededUsage(), [
        'rates' => null,
    ]);

    settle($noRates);

    expect($noRates->fresh()?->settled_at)->toBeNull()
        ->and($noRates->fresh()?->charged_cents)->toBeNull();

    // A generation that produced no image needs no numbers to settle: there is nothing to price.
    $failed = unsettledRow($this->fundedUser(1_000), GenerationStatus::Failed, null);

    settle($failed);

    expect($failed->fresh()?->settled_at)->not->toBeNull()
        ->and($failed->fresh()?->provider_cost_nanodollars?->isZero())->toBeTrue();
});

it('keeps the ledger and the balance agreeing, which is what finance:verify-integrity checks', function () {
    $succeeded = unsettledRow($this->fundedUser(1_000), GenerationStatus::Succeeded, succeededUsage());
    $failed = unsettledRow($this->fundedUser(1_000), GenerationStatus::Failed, succeededUsage());

    settle($succeeded);
    settle($failed);

    $this->artisan('finance:verify-integrity')->assertSuccessful();
});
