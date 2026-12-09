<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * `pixelforge:refresh-pricing` - the scheduled half of the pricing story.
 *
 * Rates change without the application changing, so the only honest source of a price is the one the
 * provider publishes. This command is what keeps that source warm, and it runs on a schedule as well
 * as by hand, which makes its failure mode the interesting one: an outage has to leave the estimates
 * working off the last good table rather than break the generate page.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());
});

it('publishes the provider table under the key finance reads', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    $status = Artisan::call('pixelforge:refresh-pricing');
    $output = Artisan::output();

    expect($status)->toBe(0)
        ->and(cache(config('pixelforge.pricing_cache_key'))['rates']['output_tokens'])->toBe('40.00')
        ->and($output)->toContain('40.00')
        ->and($output)->toContain('6450');

    // The cached write has to be the one the estimator reads, not a second copy under another key:
    // one request for the refresh and none for the read that follows it.
    app(ProvidesPricingSnapshot::class)->snapshot();

    Http::assertSentCount(1);
});

it('honours a cache key the deployment configured', function () {
    config()->set('pixelforge.pricing_cache_key', 'ai:pricing:staging');
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    Artisan::call('pixelforge:refresh-pricing');

    expect(cache('ai:pricing:staging'))->toBeArray()
        ->and(cache('ai:pricing:pixelforge'))->toBeNull();
});

it('leaves the last good table in place when the provider will not answer', function () {
    $unreachable = false;
    $body = PixelforgeFixture::raw('pricing');

    Http::fake(['https://pixelforge.test/*' => function () use (&$body, &$unreachable) {
        return $unreachable
            ? Http::response(PixelforgeFixture::raw('error_overloaded'), 503)
            : Http::response($body, 200);
    }]);

    Artisan::call('pixelforge:refresh-pricing');
    $unreachable = true;

    $status = Artisan::call('pixelforge:refresh-pricing');

    expect($status)->not->toBe(0)
        ->and(Artisan::output())->toContain('untouched')
        ->and(cache(config('pixelforge.pricing_cache_key'))['rates']['output_tokens'])->toBe('40.00');
});

it('says so when an outage means there is nothing to fall back on', function () {
    Http::fake([
        'https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('error_overloaded'), 503),
    ]);

    $status = Artisan::call('pixelforge:refresh-pricing');

    // The distinction matters to whoever is reading the log at 3am: stale prices are a known state,
    // no prices at all means every estimate from here on is going to fail.
    expect($status)->not->toBe(0)
        ->and(Artisan::output())->toContain('Nothing is cached')
        ->and(cache(config('pixelforge.pricing_cache_key')))->toBeNull();
});
