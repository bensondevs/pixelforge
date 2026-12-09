<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Webhooks;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PromptEdit\Generations\Actions\Webhooks\ApplyWebhookEvent;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Enums\WebhookOutcome;
use PromptEdit\Generations\Jobs\ResolveUnknownGenerationEvent;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Models\GenerationWebhookEvent;
use PromptEdit\Generations\Tests\Support\GenerationPayload;
use PromptEdit\Generations\Tests\Support\SignedDelivery;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;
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

    Queue::fake();
});

/**
 * The second half of a delivery this app could not place.
 *
 * A webhook can arrive for a generation the row for has not caught up with yet - Pixelforge posts the
 * finished generation while our own create call is still in flight, and the two only ever agree through
 * the ids they carry. The controller answers 202 and hands the question to this job rather than
 * pretending the delivery was useless, because the answer is one GET away.
 *
 * The job must never re-run anything: `GET /v1/generations/{id}` is the only provider call it may make.
 */
it('links and settles the generation once its own create response catches up', function () {
    $generation = Generation::factory()->queued()->create(['provider_generation_id' => null]);

    $event = SignedDelivery::event(GenerationPayload::succeeded());

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))->assertStatus(202);

    $receipt = GenerationWebhookEvent::query()->sole();

    expect($receipt->outcome)->toBe(WebhookOutcome::Unmatched);

    // The create response finally lands and names the provider's generation, which is exactly the
    // window the job exists to wait out.
    Generation::query()->whereKey($generation->getKey())->update([
        'provider_generation_id' => GenerationPayload::PROVIDER_GENERATION_ID,
    ]);

    Http::fake([
        'https://pixelforge.test/v1/generations/*' => Http::response(GenerationPayload::succeeded()),
    ]);

    (new ResolveUnknownGenerationEvent($receipt, GenerationPayload::PROVIDER_GENERATION_ID))
        ->handle(app(GenerationsHttpClient::class), app(ApplyWebhookEvent::class));

    $receipt->refresh();

    expect($receipt->outcome)->toBe(WebhookOutcome::Applied)
        ->and($receipt->applied_at)->not->toBeNull()
        ->and($receipt->generation_id)->toBe($generation->getKey())
        ->and($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded);

    // One look, and it is a read: nothing in this path may make the provider generate again.
    Http::assertSentCount(1);
});

it('stops looking when the provider has never heard of the generation', function () {
    $event = SignedDelivery::event(GenerationPayload::succeeded(['id' => 'gen_never_made_at_all']));

    $this->postJson('/webhooks/pixelforge', $event, SignedDelivery::headers($event))->assertStatus(202);

    $receipt = GenerationWebhookEvent::query()->sole();

    Http::fake([
        'https://pixelforge.test/v1/generations/*' => Http::response(
            GenerationPayload::error('invalid_request_error', 'not_found', 'No generation with that id exists.'),
            404,
        ),
    ]);

    (new ResolveUnknownGenerationEvent($receipt, 'gen_never_made_at_all'))
        ->handle(app(GenerationsHttpClient::class), app(ApplyWebhookEvent::class));

    // A 404 is final - no retry can turn it into a generation - so the receipt keeps saying unmatched
    // and says why, and the job does not burn its remaining attempts.
    $receipt->refresh();

    expect($receipt->outcome)->toBe(WebhookOutcome::Unmatched)
        ->and($receipt->applied_at)->toBeNull()
        ->and($receipt->generation_id)->toBeNull()
        ->and($receipt->error)->toContain('gen_never_made_at_all');

    Http::assertSentCount(1);
});

it('gives up after three looks rather than polling the provider forever', function () {
    $job = new ResolveUnknownGenerationEvent(GenerationWebhookEvent::factory()->create(), 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');

    expect($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([10, 30]);
});
