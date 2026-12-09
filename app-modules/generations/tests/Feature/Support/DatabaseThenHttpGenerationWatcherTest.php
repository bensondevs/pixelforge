<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Support\DatabaseThenHttpGenerationWatcher;
use PromptEdit\Generations\Tests\Support\GenerationPayload;
use PromptEdit\Pixelforge\Contracts\WatchesProviderGeneration;
use PromptEdit\Pixelforge\Enums\GenerationStatus as ProviderStatus;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The watcher the webhook phase leaves behind: read this app first, and only call the api if the
 * database cannot answer.
 *
 * `PixelforgeImageGateway` polls `WatchesProviderGeneration` in a loop until a generation stops
 * moving. Its default implementation asks the api every time, which was correct while polling was the
 * only way to learn anything. But a webhook delivery already writes the row, so on the many
 * generations that finish while the wait loop is sleeping, a second question to the api is a request
 * whose answer we are holding - and a request rate that scales with how busy the site is rather than
 * with how often webhooks go missing.
 *
 * What makes this safe is the `rates` condition, not the terminal one. A row can only be trusted to
 * end a wait if it carries the whole story a fresh answer would have carried, and `succeeded` without
 * rates is a row that knows the picture exists but not what it cost - exactly the payload the settle
 * path refuses to price. So that row sends the request, and the stale-sync command gets a second look.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', [
        'driver' => 'pixelforge',
        'key' => 'pk_test_0123456789abcdef',
        'url' => 'https://pixelforge.test/v1',
        'webhook_secret' => 'whsec_test_0123456789abcdef',
        'model' => 'pixelforge-image-1',
    ]);
});

it('answers a finished generation from the row a webhook already settled, without asking the api', function () {
    $generation = Generation::factory()->succeeded()->create();

    Http::fake();

    $watched = app(WatchesProviderGeneration::class)->terminalState($generation->provider_generation_id);

    Http::assertNothingSent();

    expect($watched->isTerminal())->toBeTrue()
        ->and($watched->generation->status)->toBe(ProviderStatus::Succeeded)
        ->and($watched->response)->toBeNull();
});

it('hands the row back with everything the api would have said, because the wait loop bills off it', function () {
    // The point of rebuilding the object rather than returning a flag: the gateway reads cost off the
    // generation it was handed, so a row that came back looking merely "terminal" would settle nothing.
    $generation = Generation::factory()->succeeded()->create();

    Http::fake();

    $state = app(WatchesProviderGeneration::class)->terminalState($generation->provider_generation_id)->generation;

    expect($state->id)->toBe($generation->provider_generation_id)
        ->and($state->imageUrl)->toBe($generation->image_url)
        // The four counters come back exactly as the row holds them; `total_tokens` is the one key Usage
        // derives rather than reads, and the pricer has no rate for it.
        ->and(array_intersect_key($state->usage?->toArray() ?? [], $generation->usage ?? []))->toBe($generation->usage)
        ->and($state->rates)->toBe($generation->rates)
        ->and($state->cost()->toInt())->toBe($generation->provider_cost_nanodollars?->toInt())
        ->and($state->completedAt?->getTimestamp())->toBe($generation->completed_at?->getTimestamp());
});

it('carries the provider error through the row path so a failed generation still ends the wait', function () {
    $generation = Generation::factory()->failed()->create();

    Http::fake();

    $state = app(WatchesProviderGeneration::class)->terminalState($generation->provider_generation_id)->generation;

    expect($state->status)->toBe(ProviderStatus::Failed)
        ->and($state->error?->code)->toBe('moderation_blocked')
        ->and($state->cost()->toInt())->toBe(0);

    Http::assertNothingSent();
});

it('polls a generation that has not finished, because the row cannot know the future', function () {
    $generation = Generation::factory()->queued()->create();

    Http::fake([
        'https://pixelforge.test/v1/generations/*' => Http::response(GenerationPayload::processing(), 200),
    ]);

    $watched = app(WatchesProviderGeneration::class)->terminalState($generation->provider_generation_id);

    expect($watched->isTerminal())->toBeFalse()
        ->and($watched->generation->status)->toBe(ProviderStatus::Processing)
        ->and($watched->response)->not->toBeNull();

    Http::assertSentCount(1);
});

it('asks the api about a finished row that carries no rates, rather than ending the wait on half a story', function () {
    // The hole the settle guard leaves open on purpose: succeeded with nothing to price. Trusting the
    // row here would stop the wait on a generation whose cost nobody has worked out yet.
    $generation = Generation::factory()->succeeded()->create([
        'usage' => null,
        'rates' => null,
        'provider_cost_nanodollars' => null,
        'charged_cents' => null,
        'settled_at' => null,
    ]);

    Http::fake([
        'https://pixelforge.test/v1/generations/*' => Http::response(GenerationPayload::succeeded(), 200),
    ]);

    $watched = app(WatchesProviderGeneration::class)->terminalState($generation->provider_generation_id);

    Http::assertSentCount(1);

    expect($watched->isTerminal())->toBeTrue()
        ->and($watched->generation->cost()->toInt())->toBeGreaterThan(0);
});

it('asks the api when the id belongs to nothing here, which is what a provider-only generation looks like', function () {
    Http::fake([
        'https://pixelforge.test/v1/generations/*' => Http::response(GenerationPayload::succeeded(), 200),
    ]);

    $watched = app(WatchesProviderGeneration::class)->terminalState(GenerationPayload::PROVIDER_GENERATION_ID);

    Http::assertSentCount(1);

    expect($watched->isTerminal())->toBeTrue();
});

it('claims the seam for the whole app, so the submit-and-wait loop is the one that stops polling', function () {
    // Pixelforge only ever bindIf()s its defaults, and this module registers first. Proving the resolved
    // class is the one under test is what keeps the binding honest in both directions.
    expect(app(WatchesProviderGeneration::class))->toBeInstanceOf(DatabaseThenHttpGenerationWatcher::class);
});
