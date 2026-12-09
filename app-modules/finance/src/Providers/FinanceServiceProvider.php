<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Providers;

use Illuminate\Support\ServiceProvider;
use PromptEdit\Finance\Console\Commands\VerifyCreditIntegrity;
use PromptEdit\Finance\Support\CreditBalance;
use PromptEdit\Finance\Support\Wallet\CreditBalanceWallet;
use PromptEdit\Finance\Support\Wallet\CreditLedger;
use PromptEdit\Finance\Support\Wallet\WalletTransactionIdempotency;

class FinanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/finance.php', 'finance');

        $this->registerLedger();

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
}
