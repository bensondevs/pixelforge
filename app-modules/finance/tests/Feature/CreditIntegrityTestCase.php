<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature;

use App\Models\User;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use Tests\TestCase;

/**
 * The base class the integrity command's tests need but a closure cannot give them.
 *
 * bavix writes the balance column when the surrounding database transaction
 * commits, and a RefreshDatabase test transaction is only ever rolled back, so
 * every row would read 0 and the check would prove nothing. This class therefore
 * truncates instead of rolling back - which means it has to override a trait
 * method, keep the shared in-memory SQLite connection attached across tests, and
 * truncate again on teardown. None of that is expressible as a Pest hook, and a
 * name that does not end in Test.php keeps it out of the collected suite.
 */
abstract class CreditIntegrityTestCase extends TestCase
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

    protected function fundedUser(int $cents = 1_000): User
    {
        $user = $this->user();
        if ($cents > 0) {
            app(TopUpCredits::class)($user, $cents, "purchase:{$user->id}");
        }

        return $user;
    }

    protected function user(): User
    {
        return User::factory()->create();
    }

    protected function creditWallet(User $user): Wallet
    {
        return $user->fresh()->getWalletOrFail('credits');
    }

    /**
     * The balance column as the database holds it, straight from SQL so that no
     * in-process caching can hide what a drift actually looks like.
     */
    protected function storedBalance(User $user): int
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
    protected function tamperStoredBalance(User $user, int $wrongCents): void
    {
        DB::table((string) config('wallet.wallet.table', 'wallets'))
            ->where('id', $this->creditWallet($user)->getKey())
            ->update(['balance' => $wrongCents]);
    }
}
