<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use PromptEdit\Finance\Actions\Wallet\AdjustCredits;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\Enums\CreditTransactionType;
use Tests\TestCase;

/**
 * One ledger row, read as credit vocabulary.
 *
 * CreditTransaction exists because the direction of a movement has two answers:
 * the enum says what the row was for, the amount says which way the money went,
 * and an adjustment only means something by its sign. Reading the row through this
 * object puts that rule in one place instead of at each call site.
 */
class CreditTransactionTest extends TestCase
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

    #[Test]
    public function a_hold_reads_as_the_debit_it_is(): void
    {
        $hold = app(HoldCredits::class)($this->user(), 47, 'gen-1:hold', generationId: 12);

        $credit = $hold->credit();

        $this->assertSame(CreditTransactionType::Hold, $credit->type());
        $this->assertSame(-47, $credit->amountCents());
        $this->assertTrue($credit->isDebit());
        $this->assertTrue($credit->isReversible(), 'Only a hold is expected to be given back.');
        $this->assertSame('Hold', $credit->label());
        $this->assertSame('-$0.47', $credit->formattedAmount());
        $this->assertSame('gen-1:hold', $credit->idempotencyKey());
        $this->assertSame(12, $credit->generationId());
        $this->assertNull($credit->description());
    }

    #[Test]
    public function a_purchase_reads_as_a_credit(): void
    {
        $user = User::factory()->create();

        $topUp = app(TopUpCredits::class)($user, 2_500, 'purchase:x', description: 'Starter pack');

        $credit = $topUp->credit();

        $this->assertSame(CreditTransactionType::TopUp, $credit->type());
        $this->assertSame(2_500, $credit->amountCents());
        $this->assertFalse($credit->isDebit());
        $this->assertFalse($credit->isReversible());
        $this->assertSame('Purchase', $credit->label());
        $this->assertSame('+$25.00', $credit->formattedAmount());
        $this->assertSame('Starter pack', $credit->description());
    }

    #[Test]
    public function an_adjustment_takes_its_direction_from_the_amount(): void
    {
        $user = $this->user();

        $clawback = app(AdjustCredits::class)($user, -250, 'manual:clawback', 'Goodwill clawback');
        $goodwill = app(AdjustCredits::class)($user, 500, 'manual:goodwill', 'Goodwill credit');

        $this->assertSame(CreditTransactionType::Adjustment, $clawback->credit()->type());
        $this->assertTrue($clawback->credit()->isDebit(), 'CreditTransactionType::isDebit() is deliberately silent about adjustments.');
        $this->assertFalse($clawback->credit()->isReversible());
        $this->assertFalse($goodwill->credit()->isDebit());
        $this->assertSame(500, $goodwill->credit()->amountCents());
    }

    #[Test]
    public function a_row_whose_type_cannot_be_read_still_answers(): void
    {
        $user = $this->user();
        $wallet = $user->fresh()->getWallet('credits');

        DB::table('transactions')->insert([
            'uuid' => 'raw-junk-type',
            'payable_type' => $wallet->getMorphClass(),
            'payable_id' => $wallet->getKey(),
            'wallet_id' => $wallet->getKey(),
            'type' => 'withdraw',
            'amount' => -99,
            'confirmed' => true,
            'meta' => json_encode(['type' => 'refund']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = Transaction::query()->where('wallet_id', $wallet->getKey())->where('uuid', 'raw-junk-type')->firstOrFail();

        $this->assertNull($row->credit()->type());
        $this->assertTrue($row->credit()->isDebit(), 'With no readable type the amount is the only evidence.');
        $this->assertFalse($row->credit()->isReversible());
        $this->assertSame('Entry', $row->credit()->label());
        $this->assertSame(-99, $row->credit()->amountCents());
        $this->assertNull($row->credit()->generationId());
    }
}
