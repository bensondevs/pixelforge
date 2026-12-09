<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Providers;

use Illuminate\Support\ServiceProvider;
use PromptEdit\Finance\Console\Commands\VerifyCreditIntegrity;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\ConfigPricingSnapshot;
use PromptEdit\Finance\Support\CreditBalance;
use PromptEdit\Finance\Support\PriceEstimator;
use PromptEdit\Finance\Support\Wallet\CreditBalanceWallet;
use PromptEdit\Finance\Support\Wallet\CreditLedger;
use PromptEdit\Finance\Support\Wallet\WalletTransactionIdempotency;

class FinanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/finance.php', 'finance');

        $this->registerLedger();
        $this->registerPricing();

        $this->commands([
            VerifyCreditIntegrity::class,
        ]);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }

    /**
     * The ledger services are stateless wrappers over bavix/laravel-wallet, so
     * one instance per request is enough and keeps the wallet lookups cached.
     */
    protected function registerLedger(): void
    {
        $this->app->scoped(WalletTransactionIdempotency::class);
        $this->app->scoped(CreditBalanceWallet::class);
        $this->app->scoped(CreditLedger::class);
        $this->app->scoped(CreditBalance::class);
    }

    /**
     * Where the price list comes from.
     *
     * The default reads config/finance.php so this module is usable with no provider
     * installed at all. The pixelforge module re-binds the contract with
     * CachedPricingSnapshot around an HTTP-backed source, and because module providers
     * register after their dependencies, that binding is what a full stack resolves.
     */
    protected function registerPricing(): void
    {
        $this->app->bind(ProvidesPricingSnapshot::class, fn (): ConfigPricingSnapshot => new ConfigPricingSnapshot);

        $this->app->scoped(PriceEstimator::class);
    }
}
