<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Support\Money;

use PromptEdit\Finance\Support\Money\NanoMoney;

/**
 * Every assertion here is traceable to the Pixelforge docs: money is always an
 * exact decimal string with nine decimal places, so the value object must never
 * touch floating point on the way in or the way out.
 */
it('parses a nine decimal provider string exactly', function () {
    $this->assertSame(46_125_000, NanoMoney::fromUsdString('0.046125000')->toInt());
    $this->assertSame(373_875_000, NanoMoney::fromUsdString('0.373875000')->toInt());
    $this->assertSame(1_000_000_000, NanoMoney::fromUsdString('1')->toInt());
    $this->assertSame(1_500_000_000, NanoMoney::fromUsdString('1.5')->toInt());
    $this->assertSame(-46_125_000, NanoMoney::fromUsdString('-0.046125000')->toInt());
});

it('truncates beyond nanodollar precision', function () {
    $this->assertSame(0, NanoMoney::fromUsdString('0.0000000009')->toInt());
    $this->assertSame(1, NanoMoney::fromUsdString('0.0000000019')->toInt());
    $this->assertSame(-1, NanoMoney::fromUsdString('-0.0000000019')->toInt());
});

it('round trips usd strings', function (string $usd, int $nanodollars) {
    $this->assertSame($nanodollars, NanoMoney::fromUsdString($usd)->toInt());
    $this->assertSame($usd, NanoMoney::of($nanodollars)->toUsdString(9));
})->with([
    'zero' => ['0.000000000', 0],
    'one nano' => ['0.000000001', 1],
    'docs worked example' => ['0.373875000', 373_875_000],
    'usage total' => ['0.169080000', 169_080_000],
    'whole dollar' => ['1.000000000', 1_000_000_000],
]);

it('builds from cents and whole dollars', function () {
    $this->assertSame(470_000_000, NanoMoney::fromCents(47)->toInt());
    $this->assertSame(0, NanoMoney::fromCents(0)->toInt());
    $this->assertSame(-470_000_000, NanoMoney::fromCents(-47)->toInt());
    $this->assertSame(100_000_000, NanoMoney::fromUsd(0.1)->toInt());
    $this->assertSame(373_875_000, NanoMoney::fromUsd(0.373875)->toInt());
});

it('applies markup without floating point drift', function () {
    // The docs' worst case: $0.373875 with the app's 25% markup.
    $marked = NanoMoney::fromUsdString('0.373875000')->markup(25);

    $this->assertSame(467_343_750, $marked->toInt());
    $this->assertSame('0.467343750', $marked->toUsdString(9));
});

it('markup of zero percent is a no op', function () {
    $money = NanoMoney::fromUsdString('0.373875000');

    $this->assertSame($money->toInt(), $money->markup(0)->toInt());
});

it('rounds up to whole cents for user facing charges', function () {
    expect(NanoMoney::fromUsdString('0.467343750')->ceilToCents())->toBe(47)
        ->and(NanoMoney::of(1)->ceilToCents())->toBe(1)
        ->and(NanoMoney::fromUsdString('0.460000000')->ceilToCents())->toBe(46)
        ->and(NanoMoney::zero()->ceilToCents())->toBe(0);
});

it('rounds down to whole cents', function () {
    expect(NanoMoney::fromUsdString('0.467343750')->floorToCents())->toBe(46)
        ->and(NanoMoney::fromUsdString('0.469999999')->floorToCents())->toBe(46)
        ->and(NanoMoney::fromUsdString('0.470000000')->floorToCents())->toBe(47)
        ->and(NanoMoney::zero()->floorToCents())->toBe(0);
});

it('negative amounts round towards zero when ceil to cents', function () {
    $this->assertSame(-46, NanoMoney::fromUsdString('-0.467343750')->ceilToCents());
    $this->assertSame(-47, NanoMoney::fromUsdString('-0.467343750')->floorToCents());
});

it('formats usd with the requested precision', function () {
    $money = NanoMoney::fromUsdString('0.467343750');

    expect($money->toUsdString(2))->toBe('0.47')
        ->and($money->toUsdString(3))->toBe('0.467')
        ->and($money->toUsdString(9))->toBe('0.467343750')
        ->and(NanoMoney::fromUsdString('-0.467343750')->toUsdString(2))->toBe('-0.47');
});

it('rounds half away from zero and groups the digits it shows', function () {
    expect(NanoMoney::fromUsdString('1.5')->toUsdString(0))->toBe('2')
        ->and(NanoMoney::of(1_234_567_890_123)->toUsdString(0))->toBe('1,235')
        ->and(NanoMoney::of(1_234_567_890_123)->toUsdString(2))->toBe('1,234.57')
        // Carry has to run through the whole amount, not stop at the last digit.
        ->and(NanoMoney::fromUsdString('0.999999999')->toUsdString(2))->toBe('1.00')
        ->and(NanoMoney::fromUsdString('999.995')->toUsdString(2))->toBe('1,000.00')
        // Precision outside the nanodollar range clamps instead of throwing.
        ->and(NanoMoney::of(123_456_789)->toUsdString(-1))->toBe('0')
        ->and(NanoMoney::of(305_510_000)->toUsdString(14))->toBe('0.305510000');
});

it('never renders a negative zero', function () {
    // An amount that rounds away is not a debt, so it must not wear a minus sign.
    expect(NanoMoney::of(-4_000_000)->toUsdString(2))->toBe('0.00')
        ->and((string) NanoMoney::fromUsdString('-0.004'))->toBe('0.00')
        ->and(NanoMoney::of(-49_000_000)->toUsdString(0))->toBe('0')
        ->and(NanoMoney::of(-1)->toUsdString(8))->toBe('0.00000000');
});

it('keeps the full precision string parseable as a number', function () {
    $usd = NanoMoney::of(1_234_567_890_123)->toUsdString(9);

    // Nine decimals is what the usage payload and the reconciliation report ship,
    // so it has to survive a trip back through the parser.
    expect($usd)->toBe('1234.567890123')
        ->and(NanoMoney::fromUsdString($usd)->toInt())->toBe(1_234_567_890_123);
});

it('supports arithmetic', function () {
    $cost = NanoMoney::fromUsdString('0.258000000');
    $other = NanoMoney::fromUsdString('0.100000000');

    $this->assertSame('0.358000000', $cost->add($other)->toUsdString(9));
    $this->assertSame('0.158000000', $cost->subtract($other)->toUsdString(9));
    $this->assertSame('-0.258000000', $cost->negate()->toUsdString(9));
    $this->assertTrue($cost->isPositive());
    $this->assertFalse($cost->isNegative());
    $this->assertTrue(NanoMoney::zero()->isZero());
    $this->assertTrue(NanoMoney::fromUsdString('-0.001')->isNegative());
});

it('compares and reads zero safe', function () {
    $small = NanoMoney::fromUsdString('0.001000000');
    $large = NanoMoney::fromUsdString('0.002000000');

    $this->assertSame(-1, $small->compareTo($large));
    $this->assertSame(1, $large->compareTo($small));
    $this->assertSame(0, $small->compareTo(NanoMoney::of(1_000_000)));
    $this->assertTrue($small->equals(NanoMoney::fromUsdString('0.001')));
    $this->assertTrue($small->isLessThan($large));
    $this->assertTrue($large->isGreaterThan($small));
    $this->assertTrue($small->isLessThanOrEqual($small));
});

it('exposes a stable array shape for inertia', function () {
    $this->assertSame([
        'nanodollars' => 467_343_750,
        'usd' => '0.47',
        'cents' => 46,
    ], NanoMoney::fromUsdString('0.467343750')->toArray());
});

it('is stringable', function () {
    $this->assertSame('0.47', (string) NanoMoney::fromUsdString('0.467343750'));
});
