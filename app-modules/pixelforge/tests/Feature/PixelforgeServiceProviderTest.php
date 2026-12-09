<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\Providers\ImageProvider;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\CachedPricingSnapshot;
use PromptEdit\Pixelforge\Contracts\ObservesTerminalGeneration;
use PromptEdit\Pixelforge\Contracts\ProvidesRecordedDailyCost;
use PromptEdit\Pixelforge\Contracts\WatchesProviderGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\WatchedGeneration;
use PromptEdit\Pixelforge\Exceptions\Transport\Overloaded;
use PromptEdit\Pixelforge\Gateway\PixelforgeImageGateway;
use PromptEdit\Pixelforge\PixelforgeProvider;
use PromptEdit\Pixelforge\Providers\PixelforgeServiceProvider;
use PromptEdit\Pixelforge\Support\Pricing\HttpPricingSnapshot;
use PromptEdit\Pixelforge\Support\Watching\HttpGenerationWatcher;
use PromptEdit\Pixelforge\Support\Watching\NullRecordedDailyCost;
use PromptEdit\Pixelforge\Support\Watching\NullTerminalGenerationObserver;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * What the module leaves in the container once it is installed.
 *
 * Every claim here is about a binding another package depends on: `config/ai.php` names a driver the
 * SDK cannot know without this module, finance prices through a contract whose default it registers
 * itself, and Phase 3 will rebind seams that have to resolve to something honest today. A provider
 * that silently failed to register would look fine until the first generation - which is exactly the
 * kind of failure a boot-time test is for.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());
});

it('teaches the AI SDK manager what pixelforge is', function () {
    $provider = app(AiManager::class)->instance('pixelforge');

    expect($provider)->toBeInstanceOf(PixelforgeProvider::class)
        ->and($provider)->toBeInstanceOf(ImageProvider::class)
        ->and($provider->name())->toBe('pixelforge')
        ->and($provider->imageGateway())->toBeInstanceOf(PixelforgeImageGateway::class);
});

it('replaces finance\'s config-only pricing with the provider\'s own table', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    expect(app(ProvidesPricingSnapshot::class)->snapshot()->rate('output_tokens'))->toBe('40.00');

    // Reading the endpoint is the point: config/finance.php carries a placeholder table that happens
    // to hold the same numbers today, so a binding that had lost to finance's default would still
    // price correctly - and would never send a single request while doing it.
    Http::assertSentCount(1);
});

it('reads pricing through the cache the refresh command writes', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    $pricing = app(ProvidesPricingSnapshot::class);
    $pricing->snapshot();
    $pricing->snapshot();

    // An estimate is priced on every render of the generate page; only the first one may cross the
    // network, and it must be the same cache entry `pixelforge:refresh-pricing` republishes.
    Http::assertSentCount(1);

    expect(cache(config('pixelforge.pricing_cache_key')))->toBeArray()
        ->and(app(HttpPricingSnapshot::class))->toBeInstanceOf(ProvidesPricingSnapshot::class);
});

it('estimates from the configured table when the provider has no price list', function () {
    Log::spy();
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('error_overloaded'), 503)]);

    // The binding this module installs must not make pricing *less* available than the module it
    // extends: an outage on a cold cache has to degrade to finance's config table, not throw on the
    // generate page. Rebinding the contract is only safe because of this.
    expect(app(ProvidesPricingSnapshot::class)->snapshot()->rate('output_tokens'))->toBe('40.00');

    Log::shouldHaveReceived('warning')->once();
});

it('leaves the refresh path unfloored so a failed refresh stays a failed refresh', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('error_overloaded'), 503)]);

    // If the floor sat inside the cached source, the scheduled refresh would quietly overwrite the
    // last good price list with the config placeholder every time the provider had a bad minute.
    expect(fn () => app(CachedPricingSnapshot::class)->refresh())->toThrow(Overloaded::class)
        ->and(cache(config('pixelforge.pricing_cache_key')))->toBeNull();
});

it('supplies its own defaults for a seam nobody has claimed', function () {
    // A booted app resolves the terminal seam to the generations module, which claims it. So the defaults
    // are proven the way they are actually reached: an empty container, then this module registering.
    app()->offsetUnset(WatchesProviderGeneration::class);
    app()->offsetUnset(ObservesTerminalGeneration::class);
    app()->offsetUnset(ProvidesRecordedDailyCost::class);

    (new PixelforgeServiceProvider(app()))->register();

    expect(app(WatchesProviderGeneration::class))->toBeInstanceOf(HttpGenerationWatcher::class)
        ->and(app(ObservesTerminalGeneration::class))->toBeInstanceOf(NullTerminalGenerationObserver::class)
        ->and(app(ProvidesRecordedDailyCost::class))->toBeInstanceOf(NullRecordedDailyCost::class);
});

it('leaves a seam alone when another module already claimed it', function () {
    $watcher = new class implements WatchesProviderGeneration
    {
        public function terminalState(string $providerGenerationId): WatchedGeneration
        {
            throw new RuntimeException('This watcher was only bound to prove the binding survives.');
        }
    };
    $observer = new class implements ObservesTerminalGeneration
    {
        public function observe(Generation $generation): void {}
    };
    $recorded = new class implements ProvidesRecordedDailyCost
    {
        public function dailyNanodollars(CarbonImmutable $from, CarbonImmutable $to): array
        {
            return [];
        }
    };

    // Registering a module happens once per boot, and the module that depends on pixelforge registers
    // first - so claiming a seam looks impossible from the outside. It works because pixelforge only
    // supplies a default, and a default that overwrote a claim would silently undo the whole seam.
    app()->instance(WatchesProviderGeneration::class, $watcher);
    app()->instance(ObservesTerminalGeneration::class, $observer);
    app()->instance(ProvidesRecordedDailyCost::class, $recorded);

    (new PixelforgeServiceProvider(app()))->register();

    expect(app(WatchesProviderGeneration::class))->toBe($watcher)
        ->and(app(ObservesTerminalGeneration::class))->toBe($observer)
        ->and(app(ProvidesRecordedDailyCost::class))->toBe($recorded);
});

it('registers its console commands with the kernel', function () {
    app(ConsoleKernel::class)->call('list');

    expect(collect(app(ConsoleKernel::class)->all())->keys()->filter(
        fn (string $name): bool => str_starts_with($name, 'pixelforge:'),
    )->sort()->values()->all())->toBe([
        'pixelforge:reconcile-usage',
        'pixelforge:refresh-pricing',
        'pixelforge:verify-config',
    ]);
});
