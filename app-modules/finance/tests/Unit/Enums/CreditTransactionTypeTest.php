<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Enums;

use PHPUnit\Framework\Attributes\Test;
use PromptEdit\Finance\Enums\CreditTransactionType;
use Tests\TestCase;

class CreditTransactionTypeTest extends TestCase
{
    #[Test]
    public function it_knows_which_entries_take_credits_away(): void
    {
        $this->assertTrue(CreditTransactionType::Hold->isDebit());
        $this->assertTrue(CreditTransactionType::Capture->isDebit());
        $this->assertFalse(CreditTransactionType::HoldRelease->isDebit());
        $this->assertFalse(CreditTransactionType::TopUp->isDebit());
        // An adjustment can go either way, so its direction comes from the amount.
        $this->assertFalse(CreditTransactionType::Adjustment->isDebit());
    }

    #[Test]
    public function only_a_hold_is_reversible(): void
    {
        $this->assertTrue(CreditTransactionType::Hold->isReversible());
        $this->assertFalse(CreditTransactionType::Capture->isReversible());
        $this->assertFalse(CreditTransactionType::TopUp->isReversible());
    }

    #[Test]
    public function it_signs_amounts_the_way_the_ledger_stores_them(): void
    {
        $this->assertSame(-47, CreditTransactionType::Hold->signed(47));
        $this->assertSame(47, CreditTransactionType::HoldRelease->signed(47));
        $this->assertSame(-39, CreditTransactionType::Capture->signed(39));
        $this->assertSame(500, CreditTransactionType::TopUp->signed(500));
        $this->assertSame(-250, CreditTransactionType::Adjustment->signed(-250));
        $this->assertSame(250, CreditTransactionType::Adjustment->signed(250));
    }

    #[Test]
    public function it_labels_itself_for_the_ui_instead_of_relying_on_case_names(): void
    {
        $this->assertSame('Hold', CreditTransactionType::Hold->label());
        $this->assertSame('Hold release', CreditTransactionType::HoldRelease->label());
        $this->assertSame('Charge', CreditTransactionType::Capture->label());
        $this->assertSame('Purchase', CreditTransactionType::TopUp->label());
        $this->assertSame('Adjustment', CreditTransactionType::Adjustment->label());
    }

    #[Test]
    public function it_offers_select_options_keyed_by_backing_value(): void
    {
        $this->assertSame([
            'hold' => 'Hold',
            'hold_release' => 'Hold release',
            'capture' => 'Charge',
            'top_up' => 'Purchase',
            'adjustment' => 'Adjustment',
        ], CreditTransactionType::options());
    }

    #[Test]
    public function it_finds_a_case_from_its_value(): void
    {
        $this->assertSame(CreditTransactionType::Capture, CreditTransactionType::find('capture'));
        $this->assertNull(CreditTransactionType::find('refund'));
    }
}
