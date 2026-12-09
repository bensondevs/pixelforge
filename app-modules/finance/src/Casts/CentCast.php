<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Whole cents are what a user's credit balance moves in, so credit columns stay
 * plain integers. This cast makes that explicit on the models, rejects anything
 * that is not an exact cent, and owns the one display helper the UI needs.
 *
 * @implements CastsAttributes<int|null, int|string|null>
 */
final class CentCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            throw new InvalidArgumentException("Column [{$key}] does not hold an integer amount of cents.");
        }

        return (int) $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value) && (string) (int) $value === (string) $value) {
            return (int) $value;
        }

        throw new InvalidArgumentException('Credit columns accept whole cents only.');
    }

    /**
     * Renders cents as a USD string without leaving integer arithmetic, e.g.
     * 4673 => "46.73". Null and zero both read as "0.00" so the UI never prints
     * a currency sign in front of nothing.
     */
    public static function formatCredits(?int $cents): string
    {
        $cents ??= 0;
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);

        return $sign.number_format(intdiv($absolute, 100)).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
