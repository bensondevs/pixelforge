<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Providers;

use Illuminate\Support\ServiceProvider;

class PixelforgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Secrets and the base URL stay in config/ai.php's provider block, which is what the
        // AI SDK hands the provider; this file carries only the module's non-secret knobs.
        $this->mergeConfigFrom(__DIR__ . '/../../config/pixelforge.php', 'pixelforge');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }
}
