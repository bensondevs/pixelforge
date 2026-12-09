<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature;

use App\Models\User;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Actions\Wallet\ProvisionCreditWallet;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\Support\CreditBalance;
use Tests\TestCase;

/**
 * The balance stored on a wallet is a cache of the ledger; the ledger is the truth.
 * Out-of-sync wallets are exactly the failure a billing system must be able to
 * answer on demand, so the check is a command an interviewer can run rather than a
 * claim in a README.
 *
 * Deliberately NOT RefreshDatabase: bavix writes the balance column when the
 * surrounding database transaction commits, and a test transaction is only ever
 * rolled back, so every row would still read 0 and the check would prove nothing.
 * Truncating between tests lets the package run the way it does under real traffic.
 */
class VerifyCreditIntegrityTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateEveryTable;
    }

    /**
     * Laravel hands one in-memory SQLite connection from test to test through
     * RefreshDatabaseState, and only the RefreshDatabase trait knows to pick it up.
     * Without this the first test here would truncate - or migrate - a brand-new
     * empty database instead of the one the run is using.
     */
    protected function truncateDatabaseTables(): void
    {
        $database = $this->app->make('db');

        foreach (RefreshDatabaseState::$inMemoryConnections as $name => $pdo) {
            $database->connection($name === '' ? null : $name)->setPdo($pdo);
        }

        $this->truncateEveryTable();

        $default = (string) config('database.default');

        if (config("database.connections.{$default}.database") === ':memory:') {
            $pdo = $database->connection()->getPdo();
            RefreshDatabaseState::$inMemoryConnections[$default] = $pdo;
            RefreshDatabaseState::$inMemoryConnections[null] = $pdo;
        }
    }

    /**
     * Nothing rolls back here, so the rows this class commits would outlive it and
     * be visible to the transaction-wrapped test classes that run afterwards.
     */
    protected function tearDown(): void
    {
        $this->truncateEveryTable();

        parent::tearDown();
    }

    private function fundedUser(int $cents = 1_000): User
    {
        $user = $this->user();
        if ($cents > 0) {
            app(TopUpCredits::class)($user, $cents, "purchase:{$user->id}");
        }

        return $user;
    }

    private function user(): User
    {
        return User::factory()->create();
    }

    private function creditWallet(User $user): Wallet
    {
        return $user->fresh()->getWalletOrFail('credits');
    }

    /**
     * The balance column as the database holds it, straight from SQL so that no
     * in-process caching can hide what a drift actually looks like.
     */
    private function storedBalance(User $user): int
    {
        return (int) DB::table((string) config('wallet.wallet.table', 'wallets'))
            ->where('id', $this->creditWallet($user)->getKey())
            ->value('balance');
    }

    /**
     * Makes a wallet disagree with its own history the way real drift happens: the
     * balance row is edited out of band (a crash between the ledger insert and the
     * balance write, a manual SQL fix, a migration that moved money by hand).
     */
    private function tamperStoredBalance(User $user, int $wrongCents): void
    {
        DB::table((string) config('wallet.wallet.table', 'wallets'))
            ->where('id', $this->creditWallet($user)->getKey())
            ->update(['balance' => $wrongCents]);
    }

    #[Test]
    public function a_consistent_ledger_reports_no_drift(): void
    {
        $user = $this->fundedUser();
        app(HoldCredits::class)($user, 400, 'gen-1:hold');

        $this->artisan('finance:verify-integrity')
            ->expectsOutputToContain('no drift')
            ->assertSuccessful();
    }

    #[Test]
    public function it_reports_a_wallet_whose_balance_does_not_match_the_ledger(): void
    {
        $user = $this->fundedUser();
        $this->tamperStoredBalance($user, 999_999);

        $this->artisan('finance:verify-integrity')
            ->expectsOutputToContain('drift detected')
            ->assertFailed();
    }

    #[Test]
    public function fix_rewrites_the_balance_from_the_ledger(): void
    {
        $user = $this->fundedUser();
        app(HoldCredits::class)($user, 400, 'gen-1:hold');
        $this->tamperStoredBalance($user, 999_999);

        $this->assertSame(999_999, $this->storedBalance($user));

        $this->artisan('finance:verify-integrity --fix')->assertSuccessful();

        $this->assertSame(600, $this->storedBalance($user));
        $this->assertSame(600, app(CreditBalance::class)->available($user));

        $this->artisan('finance:verify-integrity')
            ->expectsOutputToContain('no drift')
            ->assertSuccessful();
    }

    #[Test]
    public function a_wallet_without_transactions_sits_at_zero(): void
    {
        $user = $this->user();
        app(ProvisionCreditWallet::class)($user);
        $this->tamperStoredBalance($user, 5);

        $this->artisan('finance:verify-integrity --fix')->assertSuccessful();

        $this->assertSame(0, app(CreditBalance::class)->available($user));
        $this->assertSame(0, $this->storedBalance($user));
    }
}
