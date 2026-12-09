<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Money;

use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * An immutable money amount stored as integer nanodollars (1 USD = 1,000,000,000).
 *
 * Pixelforge reports money as exact decimal strings with nine decimal places
 * ("0.046125000") and never rounds, so nanodollars are the smallest integer unit
 * that can hold every value the API produces without drift. That keeps our
 * records reconcilable against GET /v1/usage to the last digit.
 *
 * User-facing charges are a different thing: they are whole cents, rounded up
 * with ceilToCents() after the markup is applied. This object can express both,
 * and no arithmetic in here ever touches floating point.
 */
final readonly class NanoMoney implements JsonSerializable, Stringable
{
    public const int NANODOLLARS_PER_USD = 1_000_000_000;

    public const int NANODOLLARS_PER_CENT = 10_000_000;

    private const int MAX_DECIMALS = 9;

    private function __construct(private int $nanodollars) {}

    public static function of(int $nanodollars): self
    {
        return new self($nanodollars);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /**
     * Parses an exact USD decimal string such as "0.046125000". Anything finer
     * than a nanodollar is truncated towards zero, which is the same thing the
     * provider does when it bills.
     */
    public static function fromUsdString(string $usd): self
    {
        $value = trim($usd);

        if (blank($value)) {
            throw new InvalidArgumentException('Cannot parse an empty amount.');
        }

        if (! is_numeric($value)) {
            throw new InvalidArgumentException("Amount [{$usd}] is not numeric.");
        }

        return new self((int) bcmul($value, (string) self::NANODOLLARS_PER_USD, 0));
    }

    public static function fromUsd(float $usd): self
    {
        return self::fromUsdString(number_format($usd, 9, '.', ''));
    }

    public static function fromCents(int $cents): self
    {
        return new self($cents * self::NANODOLLARS_PER_CENT);
    }

    public function toInt(): int
    {
        return $this->nanodollars;
    }

    public function add(self $other): self
    {
        return new self($this->nanodollars + $other->nanodollars);
    }

    public function subtract(self $other): self
    {
        return new self($this->nanodollars - $other->nanodollars);
    }

    public function negate(): self
    {
        return new self(-$this->nanodollars);
    }

    /**
     * Adds a percentage on top of the amount, truncated at nanodollar
     * precision: 373,875,000 nano at +25% is exactly 467,343,750.
     */
    public function markup(int $percent): self
    {
        if ($percent === 0) {
            return $this;
        }

        $scaled = bcmul((string) $this->nanodollars, (string) (100 + $percent), 0);

        return new self((int) bcdiv($scaled, '100', 0));
    }

    /**
     * The charge a user actually sees: rounded up, so the app never collects
     * less than the marked-up provider cost.
     */
    public function ceilToCents(): int
    {
        return self::divideRoundingUp($this->nanodollars);
    }

    public function floorToCents(): int
    {
        return self::divideRoundingDown($this->nanodollars);
    }

    /**
     * Formats as a USD string, rounding half away from zero. $decimals is clamped
     * to 0..9 because that is all the precision a nanodollar amount can hold.
     */
    public function toUsdString(int $decimals = 2): string
    {
        $decimals = max(0, min(self::MAX_DECIMALS, $decimals));
        $units = $this->roundedUnits($decimals);

        return str($this->sign($units))
            ->append($this->wholePart($units, $decimals))
            ->append($this->fractionPart($units, $decimals))
            ->toString();
    }

    public function isZero(): bool
    {
        return $this->nanodollars === 0;
    }

    public function isPositive(): bool
    {
        return $this->nanodollars > 0;
    }

    public function isNegative(): bool
    {
        return $this->nanodollars < 0;
    }

    public function equals(self $other): bool
    {
        return $this->nanodollars === $other->nanodollars;
    }

    public function compareTo(self $other): int
    {
        return $this->nanodollars <=> $other->nanodollars;
    }

    public function isLessThan(self $other): bool
    {
        return $this->nanodollars < $other->nanodollars;
    }

    public function isLessThanOrEqual(self $other): bool
    {
        return $this->nanodollars <= $other->nanodollars;
    }

    public function isGreaterThan(self $other): bool
    {
        return $this->nanodollars > $other->nanodollars;
    }

    /**
     * @return array{nanodollars: int, usd: string, cents: int}
     */
    public function toArray(): array
    {
        return [
            'nanodollars' => $this->nanodollars,
            'usd' => $this->toUsdString(),
            'cents' => $this->floorToCents(),
        ];
    }

    /**
     * @return array{nanodollars: int, usd: string, cents: int}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __toString(): string
    {
        return $this->toUsdString(2);
    }

    /**
     * The unsigned magnitude expressed in the target unit, rounded half away from
     * zero: half a unit of the least significant digit added before the divide.
     */
    private function roundedUnits(int $decimals): int
    {
        $scale = 10 ** (self::MAX_DECIMALS - $decimals);

        return intdiv(abs($this->nanodollars) + intdiv($scale, 2), $scale);
    }

    /**
     * A minus sign only when the amount still rounds to something: -0.004 is a
     * credit of nothing, not a debt.
     */
    private function sign(int $roundedUnits): string
    {
        return $this->isNegative() && $roundedUnits > 0 ? '-' : '';
    }

    /**
     * Left of the point, grouped for humans. Nine decimals is the provider's exact
     * string, so that one stays separator-free and parseable by fromUsdString().
     */
    private function wholePart(int $units, int $decimals): string
    {
        $whole = intdiv($units, 10 ** $decimals);

        return $decimals === self::MAX_DECIMALS ? (string) $whole : number_format($whole);
    }

    /**
     * The point plus exactly $decimals digits; nothing at all when the caller
     * asked for whole dollars.
     */
    private function fractionPart(int $units, int $decimals): string
    {
        if ($decimals === 0) {
            return '';
        }

        return '.' . str_pad((string) ($units % (10 ** $decimals)), $decimals, '0', STR_PAD_LEFT);
    }

    private static function divideRoundingUp(int $dividend): int
    {
        $quotient = intdiv($dividend, self::NANODOLLARS_PER_CENT);

        if ($dividend % self::NANODOLLARS_PER_CENT !== 0 && $dividend > 0) {
            $quotient++;
        }

        return $quotient;
    }

    private static function divideRoundingDown(int $dividend): int
    {
        $quotient = intdiv($dividend, self::NANODOLLARS_PER_CENT);

        if ($dividend % self::NANODOLLARS_PER_CENT !== 0 && $dividend < 0) {
            $quotient--;
        }

        return $quotient;
    }
}
