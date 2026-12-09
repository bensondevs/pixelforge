<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use PromptEdit\Finance\Support\NanoMoney;

/**
 * Stores an exact integer number of nanodollars in a bigint column and hands the
 * model a {@see NanoMoney} value object.
 *
 * Unlike a minor-unit money cast, zero is a real value here (a failed generation
 * costs zero) and stays a NanoMoney rather than turning into null.
 *
 * @implements CastsAttributes<NanoMoney|null, NanoMoney|int|string|null>
 */
final class NanoMoneyCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?NanoMoney
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof NanoMoney) {
            return $value;
        }

        if (! is_numeric($value)) {
            throw new InvalidArgumentException("Column [{$key}] does not hold a nanodollar integer.");
        }

        return NanoMoney::of((int) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof NanoMoney) {
            return $value->toInt();
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        throw new InvalidArgumentException(
            'NanoMoney columns accept a NanoMoney, an integer or a numeric string of nanodollars.'
        );
    }
}
