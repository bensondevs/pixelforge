<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Enums;

use PromptEdit\Finance\Enums\CreditTransactionType;
use Tests\TestCase;

uses(TestCase::class);

it('knows which entries take credits away', function () {
    $this->assertTrue(CreditTransactionType::Hold->isDebit());
    $this->assertTrue(CreditTransactionType::Capture->isDebit());
    $this->assertFalse(CreditTransactionType::HoldRelease->isDebit());
    $this->assertFalse(CreditTransactionType::TopUp->isDebit());
    $this->assertFalse(CreditTransactionType::Signup->isDebit());
    // An adjustment can go either way, so its direction comes from the amount.
    $this->assertFalse(CreditTransactionType::Adjustment->isDebit());
});

it('only a hold is reversible', function () {
    $this->assertTrue(CreditTransactionType::Hold->isReversible());
    $this->assertFalse(CreditTransactionType::Capture->isReversible());
    $this->assertFalse(CreditTransactionType::TopUp->isReversible());
    $this->assertFalse(CreditTransactionType::Signup->isReversible());
});

it('signs amounts the way the ledger stores them', function () {
    $this->assertSame(-47, CreditTransactionType::Hold->signed(47));
    $this->assertSame(47, CreditTransactionType::HoldRelease->signed(47));
    $this->assertSame(-39, CreditTransactionType::Capture->signed(39));
    $this->assertSame(500, CreditTransactionType::TopUp->signed(500));
    $this->assertSame(1_000, CreditTransactionType::Signup->signed(1_000));
    $this->assertSame(-250, CreditTransactionType::Adjustment->signed(-250));
    $this->assertSame(250, CreditTransactionType::Adjustment->signed(250));
});

it('labels itself for the ui instead of relying on case names', function () {
    expect(CreditTransactionType::Hold->label())->toBe('Hold')
        ->and(CreditTransactionType::HoldRelease->label())->toBe('Hold release')
        ->and(CreditTransactionType::Capture->label())->toBe('Charge')
        ->and(CreditTransactionType::TopUp->label())->toBe('Purchase')
        ->and(CreditTransactionType::Signup->label())->toBe('Welcome credit')
        ->and(CreditTransactionType::Adjustment->label())->toBe('Adjustment');
});

it('offers select options keyed by backing value', function () {
    $this->assertSame([
        'hold' => 'Hold',
        'hold_release' => 'Hold release',
        'capture' => 'Charge',
        'top_up' => 'Purchase',
        'signup' => 'Welcome credit',
        'adjustment' => 'Adjustment',
    ], CreditTransactionType::options());
});

it('finds a case from its value', function () {
    $this->assertSame(CreditTransactionType::Capture, CreditTransactionType::find('capture'));
    $this->assertNull(CreditTransactionType::find('refund'));
});
