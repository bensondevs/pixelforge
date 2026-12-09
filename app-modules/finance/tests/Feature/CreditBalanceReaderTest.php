<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use PromptEdit\Finance\Actions\Wallet\CaptureCredits;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Actions\Wallet\ReleaseHold;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Finance\Support\UserCreditBalance;
use Tests\TestCase;

/**
 * The reader is asked of the user, not handed the user.
 *
 * A reader that took the user as an argument made every call site repeat who it was
 * about and let two different users slip into one expression by accident.
 * `$user->getCreditBalance()->available()` says the same thing once and makes the
 * mixing-up impossible, which is what the submit form, the header badge and the
 * credits page all need from the same numbers.
 */
class CreditBalanceReaderTest extends TestCase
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
    public function the_user_hands_back_a_reader_bound_to_themselves(): void
    {
        $this->assertInstanceOf(UserCreditBalance::class, $this->user()->getCreditBalance());
    }

    #[Test]
    public function a_hold_splits_the_balance_into_spendable_and_reserved(): void
    {
        $user = $this->user(1_000);

        app(HoldCredits::class)($user, 400, 'gen-1:hold');

        $this->assertSame(600, $user->getCreditBalance()->available());
        $this->assertSame(400, $user->getCreditBalance()->reserved());

        app(ReleaseHold::class)($user, 400, 'gen-1:release');

        $this->assertSame(0, $user->getCreditBalance()->reserved());
        $this->assertSame(1_000, $user->getCreditBalance()->available());
    }

    #[Test]
    public function the_balance_and_the_ledger_agree_on_what_is_reserved(): void
    {
        $user = $this->user(1_000);

        app(HoldCredits::class)($user, 400, 'gen-1:hold');

        $this->assertSame(
            $user->getCreditBalance()->reserved(),
            $user->getCreditLedger()->reservedCents(),
            'The balance reader asks the ledger, so the header badge and the credits page cannot disagree.',
        );
        $this->assertSame(400, $user->getCreditLedger()->reservedCents());
    }

    #[Test]
    public function the_reader_formats_for_the_ui_and_flags_a_low_balance(): void
    {
        $user = $this->user(1_000);
        app(HoldCredits::class)($user, 970, 'gen-1:hold');

        $this->assertSame('$0.30', $user->getCreditBalance()->formatted());
        $this->assertTrue($user->getCreditBalance()->isLow());
        $this->assertFalse($this->user(5_000)->getCreditBalance()->isLow());
    }

    #[Test]
    public function an_over_captured_account_reads_as_a_negative_amount(): void
    {
        $user = $this->user(50);

        app(HoldCredits::class)($user, 47, 'gen-1:hold');
        app(ReleaseHold::class)($user, 47, 'gen-1:release');
        app(CaptureCredits::class)($user, 61, 'gen-1:capture');

        $this->assertSame(-11, $user->getCreditBalance()->available());
        $this->assertSame('-$0.11', $user->getCreditBalance()->formatted());
    }

    #[Test]
    public function asserting_affordability_is_the_check_the_submit_form_needs(): void
    {
        $user = $this->user(100);

        $user->getCreditBalance()->assertCanAfford(100);

        $this->expectException(InsufficientCredits::class);
        $user->getCreditBalance()->assertCanAfford(101);
    }

    #[Test]
    public function the_shared_props_keep_the_keys_the_inertia_page_reads(): void
    {
        $user = $this->user(1_000);
        app(HoldCredits::class)($user, 400, 'gen-1:hold');

        $this->assertSame([
            'balanceCents' => 600,
            'formatted' => '$6.00',
            'low' => false,
            'reservedCents' => 400,
        ], $user->getCreditBalance()->toSharedArray());
    }
}
