<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Providers;

use Illuminate\Support\ServiceProvider;
use PromptEdit\Generations\Observers\SettleTerminalGeneration;
use PromptEdit\Pixelforge\Contracts\ObservesTerminalGeneration;

class GenerationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/generations.php', 'generations');

        $this->app->bind(ObservesTerminalGeneration::class, SettleTerminalGeneration::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }
}
