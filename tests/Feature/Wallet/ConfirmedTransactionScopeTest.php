<?php

namespace Tests\Feature\Wallet;

use App\Models\User;
use App\Scopes\Confirmed;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\DataTransferObjects\CreditLedgerEntry;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Finance\Support\Wallet\CreditLedger;
use PromptEdit\Finance\Support\Wallet\CreditTransactionMeta;
use Tests\TestCase;

/**
 * A transaction the package left unconfirmed is a movement that has not happened
 * yet, so it must not reach the numbers a user is shown. The rule lives in one
 * invokable scope instead of being repeated on every ledger read.
 */
class ConfirmedTransactionScopeTest extends TestCase
{
    use RefreshDatabase;

    private function user(int $balanceCents = 1_000): User
    {
        $user = User::factory()->create();

        if ($balanceCents > 0) {
            app(TopUpCredits::class)($user, $balanceCents, "purchase:{$user->id}");
        }

        return $user;
    }

    private function creditsWallet(User $user): Wallet
    {
        $wallet = $user->fresh()->getWallet('credits');

        $this->assertInstanceOf(Wallet::class, $wallet);

        return $wallet;
    }

    #[Test]
    public function the_scope_drops_unconfirmed_rows_but_leaves_them_stored(): void
    {
        $user = $this->user();
        $ledger = app(CreditLedger::class);

        $this->creditsWallet($user)->withdraw(
            400,
            CreditTransactionMeta::build(CreditTransactionType::Hold, 'gen-1:hold'),
            false,
        );

        $this->assertSame(2, $ledger->query($user)->count());
        $this->assertSame(1, $ledger->query($user)->tap(new Confirmed)->count());
    }

    #[Test]
    public function an_unconfirmed_hold_never_shows_up_as_reserved_credit(): void
    {
        $user = $this->user();
        $ledger = app(CreditLedger::class);

        $this->creditsWallet($user)->withdraw(
            400,
            CreditTransactionMeta::build(CreditTransactionType::Hold, 'gen-1:hold', generationId: 7),
            false,
        );

        $entries = $ledger->entries($user);

        $this->assertSame(
            ['top_up'],
            array_map(static fn (CreditLedgerEntry $entry): ?string => $entry->type?->value, $entries),
            'An unconfirmed movement has not happened yet, so it belongs on no page.',
        );
        $this->assertSame(0, $ledger->reservedCents($user));
    }
}
