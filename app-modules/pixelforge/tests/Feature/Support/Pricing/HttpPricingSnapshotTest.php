<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Support\Pricing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PromptEdit\Finance\Support\Pricing\CachedPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\PricingSnapshot;
use PromptEdit\Pixelforge\Exceptions\Transport\Overloaded;
use PromptEdit\Pixelforge\Support\Pricing\HttpPricingSnapshot;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The pricing source this module hands finance, wrapped in the cache finance reads through.
 *
 * `CachedPricingSnapshot` is tested by finance against a stub source, so nothing here re-derives it.
 * What is worth proving is the pairing: a snapshot built from `GET /v1/pricing` actually survives the
 * trip through the cache, the network is crossed once per refresh rather than once per estimate, and
 * an outage leaves the last good table in place. Estimates are priced on every request, so a source
 * that reached the provider on each read would put a dependency on the generate page that the docs
 * never asked for.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());
});

/**
 * The pricing endpoint, answering from variables the test still holds.
 *
 * By reference rather than a second `Http::fake()` call: fakes stack instead of replacing each other,
 * so a test that wants a healthy endpoint and then an outage has to decide per request, not per stub.
 * An outage is the documented 503 with its error body, because a bare status code is not what the api
 * sends and the exception class asserted below depends on the code inside it.
 *
 * @param  string|null  $body  what the endpoint returns; the documented pricing table by default
 * @param  bool  $unreachable  flips the same endpoint into a provider that will not answer
 */
function pricingEndpoint(?string &$body = null, bool &$unreachable = false): void
{
    $body ??= PixelforgeFixture::raw('pricing');

    Http::fake(['https://pixelforge.test/*' => function () use (&$body, &$unreachable) {
        return $unreachable
            ? Http::response(PixelforgeFixture::raw('error_overloaded'), 503)
            : Http::response($body, 200);
    }]);
}

it('reads the live price list from the pricing endpoint', function () {
    pricingEndpoint();

    $snapshot = app(HttpPricingSnapshot::class)->snapshot();

    expect($snapshot)->toBeInstanceOf(PricingSnapshot::class)
        ->and($snapshot->rate('output_tokens'))->toBe('40.00')
        ->and($snapshot->outputTokens('high', '1536x1024'))->toBe(6450)
        ->and($snapshot->perReferenceImage)->toBe(765)
        ->and($snapshot->charactersPerTextToken)->toBe(4);

    Http::assertSentCount(1);
});

it('crosses the network once and serves every later read from the cache', function () {
    pricingEndpoint();
    $pricing = new CachedPricingSnapshot(app(HttpPricingSnapshot::class), 'test:pricing:pixelforge');

    $first = $pricing->snapshot();
    $second = $pricing->snapshot();
    $third = $pricing->snapshot();

    expect(Http::recorded())->toHaveCount(1)
        ->and($second->rate('reasoning_tokens'))->toBe($first->rate('reasoning_tokens'))
        ->and($third->outputTokens('medium', '1024x1024'))->toBe(1100)
        ->and(Cache::get('test:pricing:pixelforge')['rates']['output_tokens'])->toBe('40.00');
});

it('replaces what is cached only when a refresh asks for it', function () {
    $body = PixelforgeFixture::raw('pricing');
    pricingEndpoint($body);
    $pricing = new CachedPricingSnapshot(app(HttpPricingSnapshot::class), 'test:pricing:pixelforge');
    $pricing->snapshot();

    // Rates change without warning, which is why the scheduled refresh exists at all.
    $raised = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    $raised['rates']['output_tokens'] = '80.00';
    $body = json_encode($raised, JSON_THROW_ON_ERROR);

    $refreshed = $pricing->refresh();

    expect($refreshed->rate('output_tokens'))->toBe('80.00')
        ->and($pricing->snapshot()->rate('output_tokens'))->toBe('80.00')
        ->and(Http::recorded())->toHaveCount(2);
});

it('keeps pricing from the last good table when the provider goes down', function () {
    $unreachable = false;
    pricingEndpoint(unreachable: $unreachable);
    $pricing = new CachedPricingSnapshot(app(HttpPricingSnapshot::class), 'test:pricing:pixelforge');
    $pricing->snapshot();

    $unreachable = true;

    expect(fn () => $pricing->refresh())->toThrow(Overloaded::class)
        ->and(Cache::get('test:pricing:pixelforge')['rates']['output_tokens'])->toBe('40.00')
        ->and($pricing->snapshot()->outputTokens('high', '1024x1536'))->toBe(6450);

    // One call for the first fetch, one for the refresh that failed, none for the read after it.
    Http::assertSentCount(2);
});

it('refetches when the cached payload predates the current shape', function () {
    $body = PixelforgeFixture::raw('pricing');
    pricingEndpoint($body);
    $pricing = new CachedPricingSnapshot(app(HttpPricingSnapshot::class), 'test:pricing:pixelforge');

    Cache::forever('test:pricing:pixelforge', ['rates' => ['output_tokens' => '40.00']]);

    expect($pricing->snapshot()->outputTokens('high', '1536x1024'))->toBe(6450)
        ->and(Http::recorded())->toHaveCount(1);
});
