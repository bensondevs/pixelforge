<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PromptEdit\Finance\Support\NanoMoney;

/**
 * Every assertion here is traceable to the Pixelforge docs: money is always an
 * exact decimal string with nine decimal places, so the value object must never
 * touch floating point on the way in or the way out.
 */
class NanoMoneyTest extends TestCase
{
    public function test_it_parses_a_nine_decimal_provider_string_exactly(): void
    {
        $this->assertSame(46_125_000, NanoMoney::fromUsdString('0.046125000')->toInt());
        $this->assertSame(373_875_000, NanoMoney::fromUsdString('0.373875000')->toInt());
        $this->assertSame(1_000_000_000, NanoMoney::fromUsdString('1')->toInt());
        $this->assertSame(1_500_000_000, NanoMoney::fromUsdString('1.5')->toInt());
        $this->assertSame(-46_125_000, NanoMoney::fromUsdString('-0.046125000')->toInt());
    }

    public function test_it_truncates_beyond_nanodollar_precision(): void
    {
        $this->assertSame(0, NanoMoney::fromUsdString('0.0000000009')->toInt());
        $this->assertSame(1, NanoMoney::fromUsdString('0.0000000019')->toInt());
        $this->assertSame(-1, NanoMoney::fromUsdString('-0.0000000019')->toInt());
    }

    #[DataProvider('usdStringProvider')]
    public function test_it_round_trips_usd_strings(string $usd, int $nanodollars): void
    {
        $this->assertSame($nanodollars, NanoMoney::fromUsdString($usd)->toInt());
        $this->assertSame($usd, NanoMoney::of($nanodollars)->toUsdString(9));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function usdStringProvider(): array
    {
        return [
            'zero' => ['0.000000000', 0],
            'one nano' => ['0.000000001', 1],
            'docs worked example' => ['0.373875000', 373_875_000],
            'usage total' => ['0.169080000', 169_080_000],
            'whole dollar' => ['1.000000000', 1_000_000_000],
        ];
    }

    public function test_it_builds_from_cents_and_whole_dollars(): void
    {
        $this->assertSame(470_000_000, NanoMoney::fromCents(47)->toInt());
        $this->assertSame(0, NanoMoney::fromCents(0)->toInt());
        $this->assertSame(-470_000_000, NanoMoney::fromCents(-47)->toInt());
        $this->assertSame(100_000_000, NanoMoney::fromUsd(0.1)->toInt());
        $this->assertSame(373_875_000, NanoMoney::fromUsd(0.373875)->toInt());
    }

    public function test_it_applies_markup_without_floating_point_drift(): void
    {
        // The docs' worst case: $0.373875 with the app's 25% markup.
        $marked = NanoMoney::fromUsdString('0.373875000')->markup(25);

        $this->assertSame(467_343_750, $marked->toInt());
        $this->assertSame('0.467343750', $marked->toUsdString(9));
    }

    public function test_markup_of_zero_percent_is_a_no_op(): void
    {
        $money = NanoMoney::fromUsdString('0.373875000');

        $this->assertSame($money->toInt(), $money->markup(0)->toInt());
    }

    public function test_it_rounds_up_to_whole_cents_for_user_facing_charges(): void
    {
        $this->assertSame(47, NanoMoney::fromUsdString('0.467343750')->ceilToCents());
        $this->assertSame(1, NanoMoney::of(1)->ceilToCents());
        $this->assertSame(46, NanoMoney::fromUsdString('0.460000000')->ceilToCents());
        $this->assertSame(0, NanoMoney::zero()->ceilToCents());
    }

    public function test_it_rounds_down_to_whole_cents(): void
    {
        $this->assertSame(46, NanoMoney::fromUsdString('0.467343750')->floorToCents());
        $this->assertSame(46, NanoMoney::fromUsdString('0.469999999')->floorToCents());
        $this->assertSame(47, NanoMoney::fromUsdString('0.470000000')->floorToCents());
        $this->assertSame(0, NanoMoney::zero()->floorToCents());
    }

    public function test_negative_amounts_round_towards_zero_when_ceil_to_cents(): void
    {
        $this->assertSame(-46, NanoMoney::fromUsdString('-0.467343750')->ceilToCents());
        $this->assertSame(-47, NanoMoney::fromUsdString('-0.467343750')->floorToCents());
    }

    public function test_it_formats_usd_with_the_requested_precision(): void
    {
        $money = NanoMoney::fromUsdString('0.467343750');

        $this->assertSame('0.47', $money->toUsdString(2));
        $this->assertSame('0.467', $money->toUsdString(3));
        $this->assertSame('0.467343750', $money->toUsdString(9));
        $this->assertSame('-0.47', NanoMoney::fromUsdString('-0.467343750')->toUsdString(2));
    }

    public function test_it_supports_arithmetic(): void
    {
        $cost = NanoMoney::fromUsdString('0.258000000');
        $other = NanoMoney::fromUsdString('0.100000000');

        $this->assertSame('0.358000000', $cost->add($other)->toUsdString(9));
        $this->assertSame('0.158000000', $cost->subtract($other)->toUsdString(9));
        $this->assertSame('-0.258000000', $cost->negate()->toUsdString(9));
        $this->assertTrue($cost->isPositive());
        $this->assertFalse($cost->isNegative());
        $this->assertTrue(NanoMoney::zero()->isZero());
        $this->assertTrue(NanoMoney::fromUsdString('-0.001')->isNegative());
    }

    public function test_it_compares_and_reads_zero_safe(): void
    {
        $small = NanoMoney::fromUsdString('0.001000000');
        $large = NanoMoney::fromUsdString('0.002000000');

        $this->assertSame(-1, $small->compareTo($large));
        $this->assertSame(1, $large->compareTo($small));
        $this->assertSame(0, $small->compareTo(NanoMoney::of(1_000_000)));
        $this->assertTrue($small->equals(NanoMoney::fromUsdString('0.001')));
        $this->assertTrue($small->isLessThan($large));
        $this->assertTrue($large->isGreaterThan($small));
        $this->assertTrue($small->isLessThanOrEqual($small));
    }

    public function test_it_exposes_a_stable_array_shape_for_inertia(): void
    {
        $this->assertSame([
            'nanodollars' => 467_343_750,
            'usd' => '0.47',
            'cents' => 46,
        ], NanoMoney::fromUsdString('0.467343750')->toArray());
    }

    public function test_it_is_stringable(): void
    {
        $this->assertSame('0.47', (string) NanoMoney::fromUsdString('0.467343750'));
    }
}
