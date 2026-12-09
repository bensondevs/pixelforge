<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Providers;

use Illuminate\Support\ServiceProvider;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;
use PromptEdit\Pixelforge\Gateway\Http\PricingHttpClient;
use PromptEdit\Pixelforge\Gateway\Http\UsageHttpClient;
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
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }
}
