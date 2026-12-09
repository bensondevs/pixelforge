<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Providers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Ai;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\CachedPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\ConfigPricingSnapshot;
use PromptEdit\Pixelforge\Console\Commands\ReconcileUsage;
use PromptEdit\Pixelforge\Console\Commands\RefreshPricing;
use PromptEdit\Pixelforge\Console\Commands\VerifyConfig;
use PromptEdit\Pixelforge\Contracts\ObservesTerminalGeneration;
use PromptEdit\Pixelforge\Contracts\ProvidesRecordedDailyCost;
use PromptEdit\Pixelforge\Contracts\WatchesProviderGeneration;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;
use PromptEdit\Pixelforge\Gateway\Http\PricingHttpClient;
use PromptEdit\Pixelforge\Gateway\Http\UsageHttpClient;
use PromptEdit\Pixelforge\Gateway\PixelforgeImageGateway;
use PromptEdit\Pixelforge\PixelforgeProvider;
use PromptEdit\Pixelforge\Support\Config;
use PromptEdit\Pixelforge\Support\Outbound\OutboundRecorder;
use PromptEdit\Pixelforge\Support\Pricing\FallbackPricingSnapshot;
use PromptEdit\Pixelforge\Support\Pricing\HttpPricingSnapshot;
use PromptEdit\Pixelforge\Support\Watching\HttpGenerationWatcher;
use PromptEdit\Pixelforge\Support\Watching\NullRecordedDailyCost;
use PromptEdit\Pixelforge\Support\Watching\NullTerminalGenerationObserver;

class PixelforgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerConfig();
        $this->registerServices();
        $this->registerSeams();
        $this->registerPricing();
        $this->registerDriver();
        $this->registerCommands();
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }

    protected function registerConfig(): void
    {
        // Secrets and the base URL stay in config/ai.php's provider block, which is what the
        // AI SDK hands the provider; this file carries only the module's non-secret knobs.
        $this->mergeConfigFrom(__DIR__ . '/../../config/pixelforge.php', 'pixelforge');
    }

    protected function registerServices(): void
    {
        // Scoped rather than singleton: one request should read one configuration snapshot, but
        // the next queue job must see a rotated key without a redeploy.
        $this->app->scoped(Config::class);
        $this->app->scoped(OutboundRecorder::class);
        $this->app->scoped(GenerationsHttpClient::class);
        $this->app->scoped(PricingHttpClient::class);
        $this->app->scoped(UsageHttpClient::class);

        // Not scoped like the clients above: the gateway holds no state of its own, and a
        // test or a later phase that swaps one of the two seams mid-request must not be stuck
        // with the instance the container built before the swap.
        $this->app->bind(PixelforgeImageGateway::class);
    }

    protected function registerSeams(): void
    {
        // The three seams another module rebinds without touching the gateway: how a generation's state
        // is learned, who hears about it once it stops moving, and where the local half of a usage
        // comparison comes from. bindIf and not bind, because composer registers this module last -
        // whoever depends on it has already claimed these contracts by now, and a plain bind() would
        // erase that claim with the default every time. The defaults are what this module can honestly
        // offer when nobody has claimed anything: ask the api, nobody settles anything, nothing recorded.
        $this->app->bindIf(WatchesProviderGeneration::class, HttpGenerationWatcher::class);
        $this->app->bindIf(ObservesTerminalGeneration::class, NullTerminalGenerationObserver::class);
        $this->app->bindIf(ProvidesRecordedDailyCost::class, NullRecordedDailyCost::class);
    }

    protected function registerPricing(): void
    {
        // Where finance gets its rates. Its own default reads config/finance.php, and this module -
        // which depends on it, and so registers after it - replaces that with the provider's published
        // table. The cache wrapper is not optional: an estimate is priced on every request, and
        // HttpPricingSnapshot alone would put a network call behind the generate page.
        //
        // The order the three wrap each other matters more than the classes suggest. `refresh()` has to
        // reach the endpoint or fail loudly, because a refresh that quietly wrote the fallback table
        // would turn a provider outage into a price change; so the floor belongs outside the cache, on
        // the read path only, where a stale-but-real table beats no table at all.
        $this->app->bind(HttpPricingSnapshot::class);
        $this->app->scoped(
            CachedPricingSnapshot::class,
            fn ($app): CachedPricingSnapshot => new CachedPricingSnapshot(
                $app->make(HttpPricingSnapshot::class),
                $app->make(Config::class)->pricingCacheKey(),
            ),
        );
        $this->app->scoped(
            ProvidesPricingSnapshot::class,
            fn ($app): FallbackPricingSnapshot => new FallbackPricingSnapshot(
                $app->make(CachedPricingSnapshot::class),
                $app->make(ConfigPricingSnapshot::class),
            ),
        );
    }

    protected function registerDriver(): void
    {
        // The SDK has no idea what Pixelforge is until this module boots: Ai::extend() registers the
        // driver, and config/ai.php's providers.pixelforge.driver picks it up by name. The manager
        // adds the instance name to the config it hands over, which is what Provider::name() quotes.
        Ai::extend(
            'pixelforge',
            fn ($app, array $config): PixelforgeProvider => new PixelforgeProvider(
                config: $config,
                events: $app->make(Dispatcher::class),
            ),
        );
    }

    protected function registerCommands(): void
    {
        // The operator-facing half of the module: what a deploy can check, what the scheduler runs, and
        // what an admin can reconcile by hand. Only refresh-pricing is scheduled; see routes/console.php.
        $this->commands([
            VerifyConfig::class,
            RefreshPricing::class,
            ReconcileUsage::class,
        ]);
    }
}
