<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Support;

use App\Models\User;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\DataTransferObjects\CreditLedgerEntry;

/**
 * The three ways the credit tests ask for the same starting state.
 *
 * A funded user, the ledger read as [type, signed cents] oldest-first and the
 * spendable balance are repeated across the ledger, balance-reader and transaction
 * tests. They live here rather than in each file because those files share one
 * namespace, and Pest test files cannot import helpers from one another.
 * Not a *Test.php file, so the Modules suite does not collect it.
 */
final class CreditFixture
{
    /**
     * A user whose credit wallet already holds the given cents, which is the state
     * every ledger test needs before it can hold, capture or release anything.
     */
    public static function fundedUser(int $balanceCents = 10_000): User
    {
        $user = User::factory()->create();

        if ($balanceCents > 0) {
            app(TopUpCredits::class)($user, $balanceCents, "purchase:{$user->id}");
        }

        return $user;
    }

    /**
     * The ledger oldest-first as [type, signed cents], which is exactly what a
     * reviewer wants to read when proving a billing sequence.
     *
     * @return list<array{0: string|null, 1: int}>
     */
    public static function ledger(User $user): array
    {
        return array_reverse(
            array_map(
                static fn (CreditLedgerEntry $entry): array => [$entry->type?->value, $entry->amountCents],
                $user->getCreditLedger()->entries(),
            ),
        );
    }

    public static function availableCents(User $user): int
    {
        return $user->getCreditBalance()->available();
    }
}
