<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Providers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Ai;
use PromptEdit\Pixelforge\Contracts\ObservesTerminalGeneration;
use PromptEdit\Pixelforge\Contracts\WatchesProviderGeneration;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;
use PromptEdit\Pixelforge\Gateway\Http\PricingHttpClient;
use PromptEdit\Pixelforge\Gateway\Http\UsageHttpClient;
use PromptEdit\Pixelforge\Gateway\PixelforgeImageGateway;
use PromptEdit\Pixelforge\PixelforgeProvider;
use PromptEdit\Pixelforge\Support\HttpGenerationWatcher;
use PromptEdit\Pixelforge\Support\NullTerminalGenerationObserver;
use PromptEdit\Pixelforge\Support\OutboundRecorder;
use PromptEdit\Pixelforge\Support\PixelforgeConfig;

class PixelforgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Secrets and the base URL stay in config/ai.php's provider block, which is what the
        // AI SDK hands the provider; this file carries only the module's non-secret knobs.
        $this->mergeConfigFrom(__DIR__ . '/../../config/pixelforge.php', 'pixelforge');

        // Scoped rather than singleton: one request should read one configuration snapshot, but
        // the next queue job must see a rotated key without a redeploy.
        $this->app->scoped(PixelforgeConfig::class);
        $this->app->scoped(OutboundRecorder::class);
        $this->app->scoped(GenerationsHttpClient::class);
        $this->app->scoped(PricingHttpClient::class);
        $this->app->scoped(UsageHttpClient::class);
        // Not scoped like the clients above: the gateway holds no state of its own, and a
        // test or a later phase that swaps one of the two seams mid-request must not be stuck
        // with the instance the container built before the swap.
        $this->app->bind(PixelforgeImageGateway::class);

        // The two seams Phase 3 rebinds without touching the gateway: how a generation's state is
        // learned, and who hears about it once it stops moving. The defaults are the ones this phase
        // can honestly offer - ask the api, and nobody settles anything yet.
        $this->app->bind(WatchesProviderGeneration::class, HttpGenerationWatcher::class);
        $this->app->bind(ObservesTerminalGeneration::class, NullTerminalGenerationObserver::class);

        // The SDK has no idea what Pixelforge is until this module boots: Ai::extend() registers the
        // driver, and config/ai.php's providers.pixelforge.driver picks it up by name. The manager
        // adds the instance name to the config it hands over, which is what Provider::name() quotes.
        Ai::extend(
            'pixelforge',
            fn ($app, array $config): PixelforgeProvider => new PixelforgeProvider($config, $app->make(Dispatcher::class)),
        );
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }
}
