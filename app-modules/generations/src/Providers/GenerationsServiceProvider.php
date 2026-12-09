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
        // The module's own knobs live beside it, but a host application has to be able to override
        // them the way it overrides any other config file, so this is a merge rather than a publish.
        $this->mergeConfigFrom(__DIR__ . '/../../config/generations.php', 'generations');

        // Pixelforge registers after this module and only supplies a default for the seams it owns, so a
        // plain bind here wins: a generation that reaches a finish is a money event, and this module is
        // the one that knows what the money is.
        $this->app->bind(ObservesTerminalGeneration::class, SettleTerminalGeneration::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }
}
