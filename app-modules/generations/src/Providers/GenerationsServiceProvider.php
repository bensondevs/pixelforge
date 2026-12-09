<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Providers;

use Illuminate\Support\ServiceProvider;

class GenerationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The module's own knobs live beside it, but a host application has to be able to override
        // them the way it overrides any other config file, so this is a merge rather than a publish.
        $this->mergeConfigFrom(__DIR__ . '/../../config/generations.php', 'generations');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }
}
