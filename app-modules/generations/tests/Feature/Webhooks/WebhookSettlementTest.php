<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Webhooks;

use App\Models\User;
use Illuminate\Support\Facades\Queue;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Tests\Feature\CreditIntegrityTestCase;
use PromptEdit\Finance\Tests\Support\CreditFixture;
use PromptEdit\Generations\Actions\Webhooks\ApplyWebhookEvent;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Enums\WebhookOutcome;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Models\GenerationWebhookEvent;
use PromptEdit\Generations\Tests\Support\GenerationPayload;
use PromptEdit\Generations\Tests\Support\SignedDelivery;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation as PixelforgeGeneration;

uses(CreditIntegrityTestCase::class);

beforeEach(function () {
    config()->set('ai.providers.pixelforge', [
        'driver' => 'pixelforge',
        'key' => 'pk_test_0123456789abcdef',
        'url' => 'https://pixelforge.test/v1',
        'webhook_secret' => SignedDelivery::SECRET,
        'model' => 'pixelforge-image-1',
    ]);

    Queue::fake();
});

/**
 * What a webhook delivery does to money.
 *
 * Everything else about a delivery is bookkeeping; this is the part that can take credits twice or hand
 * back none. Pixelforge promises at-least-once delivery in any order, so the same terminal event can
 * arrive after a poll already settled the row, a `processing` can arrive after the `succeeded` that
 * finished it, and an attempt can die between writing the generation and recording that it did.
 *
 * Four things make those harmless, and each gets a test here: one row per event id, the monotonic
 * transition rule in `ApplyGenerationState`, `settled_at` as the gate on the settle path, and ledger
 * keys derived from the generation's uuid rather than from the delivery.
 */

/** What the standard payload costs at the configured markup, rounded up out of the user's favour. */
const WEBHOOK_CHARGED_CENTS = 39;

/**
 * A row whose hold is real money - the only state from which a webhook has anything to settle.
 *
 * @param  array<string, mixed>  $overrides
 */
function heldForWebhook(User $user, array $overrides = []): Generation
{
    $generation = Generation::factory()->for($user, 'user')->queued()->create([
        'estimated_charged_cents' => 16,
        'max_charged_cents' => 16,
        'hold_cents' => 16,
        ...$overrides,
    ]);

    app(HoldCredits::class)($user, 16, "{$generation->uuid}:hold", (int) $generation->getKey());

    return $generation;
}

/**
 * The standard succeeded payload, aimed at the row under test.
 *
 * @return array<string, mixed>
 */
function succeededEvent(Generation $generation, ?string $id = null): array
{
    return SignedDelivery::event(GenerationPayload::succeeded([
        'id' => GenerationPayload::PROVIDER_GENERATION_ID,
        'metadata' => ['app_generation_uuid' => $generation->uuid],
    ]), id: $id);
}

it('moves the money once for a generation a webhook settles', function () {
    $generation = heldForWebhook($user = $this->fundedUser(1_000), [
        'provider_generation_id' => GenerationPayload::PROVIDER_GENERATION_ID,
    ]);

    $event = succeededEvent($generation);

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))->assertNoContent();

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Succeeded)
        ->and($fresh?->charged_cents)->toBe(WEBHOOK_CHARGED_CENTS)
        ->and($fresh?->settled_at)->not->toBeNull()
        ->and($fresh?->hold_released_at)->not->toBeNull()
        ->and(GenerationWebhookEvent::query()->sole()->outcome)->toBe(WebhookOutcome::Applied);

    $this->assertSame(1_000 - WEBHOOK_CHARGED_CENTS, CreditFixture::availableCents($user));
    $this->assertSame(
        [['top_up', 1_000], ['hold', -16], ['hold_release', 16], ['capture', -WEBHOOK_CHARGED_CENTS]],
        CreditFixture::ledger($user),
    );
});

it('finds the generation by its metadata when the webhook lands before our own create response', function () {
    // The create call may still be in flight - or may have been lost entirely - while Pixelforge posts
    // the finished generation. The row has no provider id yet, so the only thing to match on is the
    // uuid this app sent inside `metadata`, which the provider echoes back on every payload.
    $generation = heldForWebhook($user = $this->fundedUser(1_000), ['provider_generation_id' => null]);

    $event = succeededEvent($generation);

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))->assertNoContent();

    $fresh = $generation->fresh();

    expect($fresh?->provider_generation_id)->toBe(GenerationPayload::PROVIDER_GENERATION_ID)
        ->and($fresh?->status)->toBe(GenerationStatus::Succeeded)
        ->and($fresh?->charged_cents)->toBe(WEBHOOK_CHARGED_CENTS)
        ->and(GenerationWebhookEvent::query()->sole()->generation_id)->toBe($generation->getKey());

    $this->assertSame([
        ['top_up', 1_000],
        ['hold', -16],
        ['hold_release', 16],
        ['capture', -WEBHOOK_CHARGED_CENTS],
    ], CreditFixture::ledger($user));
});

it('takes nothing and leaves no ledger entry for a delivery signed with somebody else\'s secret', function () {
    $generation = heldForWebhook($user = $this->fundedUser(1_000));

    $event = succeededEvent($generation);

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event, secret: SignedDelivery::WRONG_SECRET))
        ->assertStatus(400);

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Queued)
        ->and($fresh?->charged_cents)->toBeNull()
        ->and($fresh?->settled_at)->toBeNull();

    // An unverified delivery may not touch the money, and the money it could have touched is the hold:
    // 16 cents withdrawn when the generation started, still withdrawn, still reserved, never captured.
    $this->assertSame(1_000 - 16, CreditFixture::availableCents($user));
    $this->assertSame(16, $user->getCreditBalance()->reserved());
    $this->assertSame([['top_up', 1_000], ['hold', -16]], CreditFixture::ledger($user));
});

it('does not bill twice because Pixelforge posted the same event again', function () {
    $generation = heldForWebhook($user = $this->fundedUser(1_000));

    $event = succeededEvent($generation);

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))->assertNoContent();

    $ledger = CreditFixture::ledger($user);
    $available = CreditFixture::availableCents($user);
    $appliedAt = GenerationWebhookEvent::query()->sole()->applied_at;

    // The documented retry curve: 10s, 30s, 2m, 10m, 15m, all for one event. Whatever the provider's
    // reason for not hearing the first 2xx, the second delivery must not be a second charge.
    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event, attempt: 2))
        ->assertNoContent();

    expect($generation->fresh()?->charged_cents)->toBe(WEBHOOK_CHARGED_CENTS)
        ->and($generation->fresh()?->event_sequence)->toBe(1);

    $this->assertSame($ledger, CreditFixture::ledger($user));
    $this->assertSame($available, CreditFixture::availableCents($user));

    $receipt = GenerationWebhookEvent::query()->sole();

    expect($receipt->outcome)->toBe(WebhookOutcome::IgnoredDuplicate)
        ->and($receipt->applied_at?->getTimestamp())->toBe($appliedAt?->getTimestamp());
});

it('still settles exactly once when an earlier attempt died before it recorded the outcome', function () {
    $generation = heldForWebhook($user = $this->fundedUser(1_000));

    $event = succeededEvent($generation);

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))->assertNoContent();

    // The crash this suite has to survive: the generation write committed, the receipt stamp did not, so
    // the retry looks like a first delivery while the row is already finished. Dedupe alone would have
    // lost the terminal event forever, which is why the money is keyed by the generation rather than by
    // the delivery.
    GenerationWebhookEvent::query()->update([
        'outcome' => WebhookOutcome::Received->value,
        'applied_at' => null,
    ]);

    $ledger = CreditFixture::ledger($user);

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event, attempt: 2))
        ->assertNoContent();

    expect($generation->fresh()?->charged_cents)->toBe(WEBHOOK_CHARGED_CENTS)
        ->and($generation->fresh()?->event_sequence)->toBe(1)
        ->and(GenerationWebhookEvent::query()->sole()->outcome)->toBe(WebhookOutcome::IgnoredStale);

    $this->assertSame($ledger, CreditFixture::ledger($user));
});

it('never moves a settled generation back when a processing event arrives late', function () {
    $generation = heldForWebhook($user = $this->fundedUser(1_000));

    $succeeded = succeededEvent($generation);

    $this->postJson('/webhooks/pixelforge', $succeeded, SignedDelivery::headers($succeeded))->assertNoContent();

    $ledger = CreditFixture::ledger($user);

    // A retried `generation.processing` can arrive after the `generation.succeeded` that finished the
    // row. Moving it back would hand the user credits they have already spent.
    $processing = SignedDelivery::event(
        GenerationPayload::processing([
            'id' => GenerationPayload::PROVIDER_GENERATION_ID,
            'metadata' => ['app_generation_uuid' => $generation->uuid],
        ]),
        type: 'generation.processing',
    );

    $this->postJson('/webhooks/pixelforge', $processing, SignedDelivery::headers($processing))
        ->assertNoContent();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->fresh()?->usage)->toBe(GenerationPayload::succeeded()['usage'])
        ->and($generation->fresh()?->event_sequence)->toBe(1)
        ->and(GenerationWebhookEvent::query()->where('event_id', $processing['id'])->sole()->outcome)
        ->toBe(WebhookOutcome::IgnoredStale);

    $this->assertSame($ledger, CreditFixture::ledger($user));
});

it('gives the whole hold back and bills nothing for a generation Pixelforge says failed', function () {
    $generation = heldForWebhook($user = $this->fundedUser(1_000));

    $event = SignedDelivery::event(
        GenerationPayload::failed([
            'id' => GenerationPayload::PROVIDER_GENERATION_ID,
            'metadata' => ['app_generation_uuid' => $generation->uuid],
        ]),
        type: 'generation.failed',
    );

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))->assertNoContent();

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Failed)
        ->and($fresh?->charged_cents)->toBeNull()
        ->and($fresh?->provider_error_code)->toBe('internal_error')
        ->and($fresh?->hold_released_at)->not->toBeNull();

    $this->assertSame(1_000, CreditFixture::availableCents($user));
    $this->assertSame([['top_up', 1_000], ['hold', -16], ['hold_release', 16]], CreditFixture::ledger($user));
});

it('accepts the provider object the ingest path hands it rather than only the stored receipt', function () {
    // `ApplyWebhookEvent` names two classes Generation: the row this app owns, and the provider's own
    // object. What it is handed is the second - the controller has already read the payload once, and a
    // delivery it could not read is refused before this code is reached - so a guard written against the
    // first refuses every authenticated delivery without an exception anywhere: the row keeps its hold,
    // the receipt says `unmatched`, and Pixelforge is asked to retry an event that will never be taken.
    // Asserted on the action rather than the endpoint because a 202 cannot tell a wrong type guard from a
    // genuinely unknown generation; only the money says whether the delivery was read at all.
    $generation = heldForWebhook($user = $this->fundedUser(1_000), [
        'provider_generation_id' => GenerationPayload::PROVIDER_GENERATION_ID,
    ]);

    $event = succeededEvent($generation);

    $receipt = GenerationWebhookEvent::factory()->create([
        'event_id' => $event['id'],
        'payload' => $event,
    ]);

    $outcome = app(ApplyWebhookEvent::class)(
        delivery: $receipt,
        state: PixelforgeGeneration::fromResponse($event['data']['object']),
    );

    expect($outcome)->toBe(WebhookOutcome::Applied)
        ->and($receipt->fresh()?->applied_at)->not->toBeNull()
        ->and($receipt->fresh()?->generation_id)->toBe($generation->getKey())
        ->and($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->fresh()?->charged_cents)->toBe(WEBHOOK_CHARGED_CENTS);

    $this->assertSame(1_000 - WEBHOOK_CHARGED_CENTS, CreditFixture::availableCents($user));
});
