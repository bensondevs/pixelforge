<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Webhooks;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Enums\WebhookOutcome;
use PromptEdit\Generations\Jobs\ResolveUnknownGenerationEvent;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Models\GenerationWebhookEvent;
use PromptEdit\Generations\Tests\Support\GenerationPayload;
use PromptEdit\Generations\Tests\Support\SignedDelivery;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.providers.pixelforge', [
        'driver' => 'pixelforge',
        'key' => 'pk_test_0123456789abcdef',
        'url' => 'https://pixelforge.test/v1',
        'webhook_secret' => SignedDelivery::SECRET,
        'model' => 'pixelforge-image-1',
    ]);

    // A delivery that settles a generation queues a copy of the picture. That job is the subject of its
    // own file; here the fake keeps this suite from fetching over http on every POST.
    Queue::fake();
});

/**
 * The ingest endpoint, end to end.
 *
 * Webhooks are how this app learns that a generation finished, and Pixelforge promises delivery at least
 * once, in any order, sometimes before its own create response has returned. So the questions this file
 * asks are the ones a support ticket asks back: did the delivery arrive, did we believe it, what did we
 * decide, and would doing it twice cost anybody anything.
 *
 * The answers are ordered deliberately. The receipt is written first, by middleware, because a delivery
 * that was then rejected is still evidence. Shape is settled second, by the FormRequest, because a
 * request this app cannot even name deserves a non-2xx. Only then does anything look at a generation.
 */
it('writes the receipt for a delivery it cannot match, then asks the provider later', function () {
    $event = SignedDelivery::event(GenerationPayload::succeeded());

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))
        ->assertStatus(202);

    $receipt = GenerationWebhookEvent::query()->sole();

    expect($receipt->event_id)->toBe($event['id'])
        ->and($receipt->type)->toBe('generation.succeeded')
        ->and($receipt->delivery_attempt)->toBe(1)
        ->and($receipt->signature_valid)->toBeTrue()
        ->and($receipt->outcome)->toBe(WebhookOutcome::Unmatched)
        ->and($receipt->generation_id)->toBeNull()
        ->and($receipt->applied_at)->toBeNull()
        // The whole body is stored, not a reference, so the receipt stays readable after the generation
        // it describes is deleted.
        ->and($receipt->payload)->toBe($event);

    Queue::assertPushed(ResolveUnknownGenerationEvent::class, function (ResolveUnknownGenerationEvent $job) use ($receipt) {
        return $job->delivery->is($receipt)
            && $job->providerGenerationId === GenerationPayload::PROVIDER_GENERATION_ID;
    });
});

it('answers a dashboard ping without writing anything at all', function () {
    $event = SignedDelivery::ping();

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))
        ->assertNoContent();

    // A ping names no generation and moves no money, and a history of dashboard button presses is
    // noise in what is otherwise an audit trail.
    expect(GenerationWebhookEvent::query()->count())->toBe(0)
        ->and(Generation::query()->count())->toBe(0);
});

it('settles a generation from a signed delivery and marks the receipt applied', function () {
    $generation = Generation::factory()->queued()->create();

    $event = SignedDelivery::event(GenerationPayload::succeeded([
        'metadata' => ['app_generation_uuid' => $generation->uuid],
    ]));

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))
        ->assertNoContent();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->fresh()?->event_sequence)->toBe(1)
        ->and(GenerationWebhookEvent::query()->sole()->outcome)->toBe(WebhookOutcome::Applied);
});

it('refuses a delivery signed with somebody else\'s secret', function () {
    $generation = Generation::factory()->queued()->create();

    $event = SignedDelivery::event(GenerationPayload::succeeded([
        'metadata' => ['app_generation_uuid' => $generation->uuid],
    ]));

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event, secret: SignedDelivery::WRONG_SECRET))
        ->assertStatus(400);

    $receipt = GenerationWebhookEvent::query()->sole();

    // Recorded, then refused: a non-2xx makes Pixelforge retry, and the row is what tells us later that
    // the retries were not ours to accept.
    expect($receipt->signature_valid)->toBeFalse()
        ->and($receipt->outcome)->toBe(WebhookOutcome::Received)
        ->and($receipt->applied_at)->toBeNull()
        ->and($generation->fresh()?->status)->toBe(GenerationStatus::Queued)
        ->and($generation->fresh()?->event_sequence)->toBe(0)
        ->and($generation->fresh()?->settled_at)->toBeNull();
});

it('refuses a delivery that arrives with no signature header', function () {
    $event = SignedDelivery::event(GenerationPayload::succeeded());

    $headers = Arr::except(SignedDelivery::headers($event), ['Pixelforge-Signature']);

    $this->postJson('/webhooks/pixelforge', $event, $headers)->assertStatus(400);

    expect(GenerationWebhookEvent::query()->sole()->signature_valid)->toBeFalse();
});

it('refuses a body that was rewritten after it was signed', function () {
    $generation = Generation::factory()->queued()->create();

    $event = SignedDelivery::event(GenerationPayload::succeeded([
        'metadata' => ['app_generation_uuid' => $generation->uuid],
    ]));

    // Same key, same url, different price: the digest covers the bytes, so a delivery that only has to
    // parse like the original is not the original.
    $this->postJson('/webhooks/pixelforge', SignedDelivery::tampered($event), SignedDelivery::headers($event))
        ->assertStatus(400);

    $receipt = GenerationWebhookEvent::query()->sole();

    expect($receipt->signature_valid)->toBeFalse()
        ->and(data_get($receipt->payload, 'data.object.usage.output_tokens'))->toBe(999_999)
        ->and($generation->fresh()?->usage)->toBeNull()
        ->and($generation->fresh()?->charged_cents)->toBeNull();
});

it('rejects a delivery that does not name an event at all', function () {
    $event = SignedDelivery::event(GenerationPayload::succeeded());

    $response = $this->postJson(
        '/webhooks/pixelforge',
        Arr::except($event, ['id']),
        Arr::except(SignedDelivery::headers($event), ['Pixelforge-Event-Id']),
    );

    // There is nothing to key a receipt on, so nothing is recorded - and a 422 is a retry, which costs
    // Pixelforge a few seconds and costs us a delivery we could not have acted on anyway.
    $response->assertStatus(422);

    expect(GenerationWebhookEvent::query()->count())->toBe(0)
        ->and(Generation::query()->count())->toBe(0);
});

it('rejects an event type header this app does not know but keeps the delivery', function () {
    $event = SignedDelivery::event(GenerationPayload::succeeded());

    $this->postJson('/webhooks/pixelforge', $event, [
        ...SignedDelivery::headers($event),
        'Pixelforge-Event-Type' => 'generation.cancelled',
    ])->assertStatus(422);

    // The header is what routing is read off, so an unlisted value is a provider change this code has
    // not accounted for. The receipt still says the delivery happened and that we declined to act.
    $receipt = GenerationWebhookEvent::query()->sole();

    expect($receipt->signature_valid)->toBeTrue()
        ->and($receipt->outcome)->toBe(WebhookOutcome::Received)
        ->and($receipt->applied_at)->toBeNull();
});

it('routes a delivery it cannot name by the generation object it carries', function () {
    $generation = Generation::factory()->queued()->create();

    $event = SignedDelivery::event(
        GenerationPayload::succeeded(['metadata' => ['app_generation_uuid' => $generation->uuid]]),
        type: 'generation.finished',
    );

    $this->postJson('/webhooks/pixelforge', $event, Arr::except(SignedDelivery::headers($event), ['Pixelforge-Event-Type']))
        ->assertNoContent();

    // A new event type in the body is not a reason to lose a finished generation: the object's own
    // status decides, which is what the api reference tells a receiver to go by.
    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and(GenerationWebhookEvent::query()->sole()->outcome)->toBe(WebhookOutcome::Applied);
});

it('counts a redelivery against the same receipt instead of writing a second one', function () {
    $generation = Generation::factory()->queued()->create();

    $event = SignedDelivery::event(GenerationPayload::succeeded([
        'metadata' => ['app_generation_uuid' => $generation->uuid],
    ]));

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))->assertNoContent();

    $appliedAt = GenerationWebhookEvent::query()->sole()->applied_at;
    expect($appliedAt)->not->toBeNull();

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event, attempt: 2))
        ->assertNoContent();

    $receipt = GenerationWebhookEvent::query()->sole();

    // One row per event id is the dedupe the database enforces. The attempt counter says how many times
    // the provider pushed, `applied_at` keeps the moment the generation actually moved, and neither
    // number is a second write to either.
    expect($receipt->delivery_attempt)->toBe(2)
        ->and($receipt->outcome)->toBe(WebhookOutcome::IgnoredDuplicate)
        ->and($receipt->applied_at?->getTimestamp())->toBe($appliedAt?->getTimestamp())
        ->and($generation->fresh()?->event_sequence)->toBe(1);
});

it('keeps the webhook out of the session and forgery pipeline a provider cannot satisfy', function () {
    $route = Route::getRoutes()->getByName('webhooks.pixelforge');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('webhooks/pixelforge');

    $middleware = app(Router::class)->gatherRouteMiddleware($route);

    // Laravel skips its own CSRF check whenever the suite runs, so the request below cannot prove this -
    // the route simply has to sit outside the group that would demand a token and a session.
    expect($middleware)->not->toContain(PreventRequestForgery::class)
        ->and($middleware)->not->toContain('web')
        ->and(app(PreventRequestForgery::class)->getExcludedPaths())->toContain('webhooks/*');

    $this->post('/webhooks/pixelforge', [], ['Accept' => 'application/json'])->assertStatus(422);
});
