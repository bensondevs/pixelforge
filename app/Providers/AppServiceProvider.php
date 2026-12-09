<?php

namespace App\Providers;

use App\Models\User;
use App\Policies\GenerationPolicy;
use Bavix\Wallet\WalletConfigure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use PromptEdit\Generations\Models\Generation;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAuthorization();
    }

    /**
     * Name the rules that framework guessing would never find.
     *
     * Policy discovery looks next to the model, and the model lives in a module namespace with no
     * Policies directory of its own, so a generation would silently fall back to "nobody may see it"
     * - or worse, to whatever a later auto-discovered class decided. One named line here is the only
     * place any of it is wired.
     *
     * `Gate::before()` is the part to read twice. Returning true for an admin short-circuits every
     * policy in the app, `GenerationPolicy` included, so an admin can open somebody else's generation
     * and read their prompt: that is the point of an operator account in a support tool, and it is the
     * reason the spend report is the only admin screen this brief asks for. It is a privacy exception,
     * not an absence of one - which is why `User::isAdmin()` is the single thing that grants it, and
     * why the flag is not fillable.
     */
    protected function configureAuthorization(): void
    {
        Gate::policy(Generation::class, GenerationPolicy::class);

        Gate::define('admin', fn (User $user): bool => $user->isAdmin());

        Gate::before(fn (?User $user): ?bool => $user?->isAdmin() === true ? true : null);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        // The finance module ships the wallet schema (decimal(64,0) balances
        // instead of the package's decimal(11,2)), so the package's own
        // migrations must not run.
        WalletConfigure::ignoreMigrations();

        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
