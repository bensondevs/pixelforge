<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use PromptEdit\Finance\Actions\Wallet\AdjustCredits;
use PromptEdit\Finance\Actions\Wallet\CaptureCredits;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Actions\Wallet\ReleaseHold;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\DataTransferObjects\CreditLedgerEntry;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use Tests\TestCase;

/**
 * The billing rule the whole app hangs on: submit debits a worst-case hold,
 * succeeded releases it and captures the actual amount, failed releases it and
 * captures nothing. Every action is keyed by an idempotency key, so a replayed
 * webhook or a retried job can never charge anybody twice.
 *
 * Credits are a bavix/laravel-wallet balance measured in whole cents; the
 * business reason for a movement lives in the transaction meta.
 */
class CreditLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function user(int $balanceCents = 10_000): User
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
    private function ledger(User $user): array
    {
        return array_reverse(
            array_map(
                static fn (CreditLedgerEntry $entry): array => [$entry->type?->value, $entry->amountCents],
                $user->getCreditLedger()->entries(),
            ),
        );
    }

    private function balance(User $user): int
    {
        return $user->getCreditBalance()->available();
    }

    #[Test]
    public function it_opens_the_credit_wallet_the_first_time_credits_are_purchased(): void
    {
        $user = $this->user(0);

        $this->assertSame(0, Wallet::query()->where('slug', 'credits')->count());

        app(TopUpCredits::class)($user, 2_500, 'purchase:seed');

        $wallet = $user->fresh()->getWallet('credits');

        $this->assertInstanceOf(Wallet::class, $wallet);
        $this->assertSame(2_500, $wallet->balanceInt);
        $this->assertSame(2_500, $this->balance($user));
    }

    #[Test]
    public function a_hold_moves_cents_out_of_the_balance_and_records_a_debit(): void
    {
        $user = $this->user();

        app(HoldCredits::class)($user, 47, 'gen-1:hold');

        $this->assertSame(9_953, $this->balance($user));
        $this->assertSame([['top_up', 10_000], ['hold', -47]], $this->ledger($user));
    }

    #[Test]
    public function it_refuses_to_hold_more_than_the_balance_and_charges_nothing(): void
    {
        $user = $this->user(30);

        try {
            app(HoldCredits::class)($user, 47, 'gen-1:hold');
            $this->fail('Expected InsufficientCredits to be thrown.');
        } catch (InsufficientCredits $exception) {
            $this->assertSame(47, $exception->requiredCents);
            $this->assertSame(30, $exception->availableCents);
            $this->assertStringContainsString('$0.47', $exception->toValidationMessage());
        }

        $this->assertSame(30, $this->balance($user));
        $this->assertSame([['top_up', 30]], $this->ledger($user));
    }

    #[Test]
    public function a_replayed_idempotency_key_is_a_no_op(): void
    {
        $user = $this->user();
        $hold = app(HoldCredits::class);

        $first = $hold($user, 47, 'gen-1:hold');
        $second = $hold($user, 47, 'gen-1:hold');

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame(1, Transaction::query()->where('meta->idempotency_key', 'gen-1:hold')->count());
        $this->assertSame(9_953, $this->balance($user));
    }

    #[Test]
    public function hold_then_release_returns_the_balance_to_where_it_started(): void
    {
        $user = $this->user();

        app(HoldCredits::class)($user, 47, 'gen-1:hold');
        app(ReleaseHold::class)($user, 47, 'gen-1:release');

        $this->assertSame(10_000, $this->balance($user));
        $this->assertSame([['top_up', 10_000], ['hold', -47], ['hold_release', 47]], $this->ledger($user));
    }

    #[Test]
    public function a_replayed_release_never_double_refunds(): void
    {
        $user = $this->user();
        $release = app(ReleaseHold::class);

        app(HoldCredits::class)($user, 47, 'gen-1:hold');
        $release($user, 47, 'gen-1:release');
        $again = $release($user, 47, 'gen-1:release');

        $this->assertNull($again);
        $this->assertSame(10_000, $this->balance($user));
    }

    #[Test]
    public function settling_a_succeeded_generation_nets_out_at_the_actual_cost(): void
    {
        $user = $this->user();

        app(HoldCredits::class)($user, 47, 'gen-1:hold');      // worst case estimate
        app(ReleaseHold::class)($user, 47, 'gen-1:release');
        app(CaptureCredits::class)($user, 39, 'gen-1:capture'); // what it really cost

        $this->assertSame(9_961, $this->balance($user));
        $this->assertSame([
            ['top_up', 10_000],
            ['hold', -47],
            ['hold_release', 47],
            ['capture', -39],
        ], $this->ledger($user));
        $this->assertSame(
            39,
            $user->getCreditLedger()->capturedCents(),
            'The spend summary shows what the generations actually cost, not what was parked in holds.',
        );
    }

    #[Test]
    public function capturing_more_than_was_held_is_allowed_and_shows_as_a_negative_balance(): void
    {
        $user = $this->user(50);

        app(HoldCredits::class)($user, 47, 'gen-1:hold');
        app(ReleaseHold::class)($user, 47, 'gen-1:release');
        app(CaptureCredits::class)($user, 61, 'gen-1:capture');

        $this->assertSame(-11, $this->balance($user));
        $this->assertSame('-$0.11', $user->getCreditBalance()->formatted());
    }

    #[Test]
    public function a_failed_generation_only_releases_the_hold(): void
    {
        $user = $this->user();

        app(HoldCredits::class)($user, 47, 'gen-1:hold');
        app(ReleaseHold::class)($user, 47, 'gen-1:release');

        $this->assertSame(['top_up', 'hold', 'hold_release'], array_column($this->ledger($user), 0), 'A generation that never succeeded must not be captured.');
        $this->assertSame(10_000, $this->balance($user));
    }

    #[Test]
    public function zero_amounts_never_touch_the_ledger(): void
    {
        $user = $this->user();

        $this->assertNull(app(HoldCredits::class)($user, 0, 'gen-1:hold'));
        $this->assertNull(app(ReleaseHold::class)($user, 0, 'gen-1:release'));
        $this->assertNull(app(CaptureCredits::class)($user, 0, 'gen-1:capture'));
        $this->assertNull(app(TopUpCredits::class)($user, 0, 'purchase:x'));

        $this->assertSame(1, Transaction::query()->count());
    }

    #[Test]
    public function an_admin_adjustment_can_move_the_balance_either_way(): void
    {
        $user = $this->user(1_000);

        app(AdjustCredits::class)($user, -250, 'manual:goodwill', 'Goodwill refund reversal');
        app(AdjustCredits::class)($user, 500, 'manual:promo', 'Launch credit');

        $this->assertSame(1_250, $this->balance($user));
        $this->assertSame(['top_up', 'adjustment', 'adjustment'], array_column($this->ledger($user), 0));
    }

    #[Test]
    public function it_exposes_the_generation_a_charge_belongs_to(): void
    {
        $user = $this->user();

        $hold = app(HoldCredits::class)($user, 47, 'gen-1:hold', generationId: 12345);

        $this->assertInstanceOf(Transaction::class, $hold);

        $credit = $hold->credit();

        $this->assertSame(12345, $credit->generationId());
        $this->assertSame(CreditTransactionType::Hold, $credit->type());
        $this->assertSame(-47, $credit->amountCents());
        $this->assertSame(1, Transaction::query()->where('meta->generation_id', 12345)->count());
    }

    #[Test]
    public function it_separates_what_is_held_from_what_is_spendable(): void
    {
        $user = $this->user(1_000);
        $balance = $user->getCreditBalance();

        app(HoldCredits::class)($user, 400, 'gen-1:hold');

        $this->assertSame(600, $balance->available());
        $this->assertSame(400, $balance->reserved());

        app(ReleaseHold::class)($user, 400, 'gen-1:release');

        $this->assertSame(0, $balance->reserved());
        $this->assertSame(1_000, $balance->available());
    }

    #[Test]
    public function the_ledger_entry_reads_the_way_the_credits_page_needs_it(): void
    {
        $user = $this->user(1_000);

        app(HoldCredits::class)($user, 47, 'gen-1:hold', generationId: 7);

        $entry = $user->getCreditLedger()->entries()[0];

        $this->assertSame('Hold', $entry->label);
        $this->assertSame('-$0.47', $entry->formattedAmount);
        $this->assertSame(7, $entry->generationId);
        $this->assertSame('hold', $entry->toArray()['type']);
    }

    #[Test]
    public function the_balance_helper_describes_a_low_balance_for_the_ui(): void
    {
        $user = $this->user(1_000);
        app(HoldCredits::class)($user, 970, 'gen-1:hold');

        $balance = $user->getCreditBalance();

        $this->assertSame(30, $balance->available());
        $this->assertSame('$0.30', $balance->formatted());
        $this->assertTrue($balance->isLow());
        $this->assertFalse($this->user(5_000)->getCreditBalance()->isLow());
    }

    #[Test]
    public function assert_can_afford_is_the_check_the_submit_form_needs(): void
    {
        $user = $this->user(100);

        $user->getCreditBalance()->assertCanAfford(100);

        $this->expectException(InsufficientCredits::class);
        $user->getCreditBalance()->assertCanAfford(101);
    }
}
