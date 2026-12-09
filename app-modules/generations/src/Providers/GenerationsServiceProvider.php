<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Providers;

use Illuminate\Support\ServiceProvider;
use PromptEdit\Generations\Console\Commands\SyncStaleGenerations;
use PromptEdit\Generations\Observers\SettleTerminalGeneration;
use PromptEdit\Generations\Support\DatabaseThenHttpGenerationWatcher;
use PromptEdit\Generations\Support\RecordedDailyGenerationCost;
use PromptEdit\Pixelforge\Contracts\ObservesTerminalGeneration;
use PromptEdit\Pixelforge\Contracts\ProvidesRecordedDailyCost;
use PromptEdit\Pixelforge\Contracts\WatchesProviderGeneration;

class GenerationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/generations.php', 'generations');

        // The three seams Pixelforge offers as `bindIf` defaults, claimed here because this module owns
        // the table they ask about. `bind` and not `bindIf`: this provider registers first, so a default
        // applied later would erase the claim - which for the watcher would silently put a poll back on
        // every generation that a webhook had already settled.
        $this->app->bind(ObservesTerminalGeneration::class, SettleTerminalGeneration::class);
        $this->app->bind(WatchesProviderGeneration::class, DatabaseThenHttpGenerationWatcher::class);
        $this->app->bind(ProvidesRecordedDailyCost::class, RecordedDailyGenerationCost::class);

        $this->commands([
            SyncStaleGenerations::class,
        ]);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }
}
