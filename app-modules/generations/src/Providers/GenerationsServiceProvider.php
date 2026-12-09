<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Providers;

use Illuminate\Support\ServiceProvider;

class GenerationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }
}
