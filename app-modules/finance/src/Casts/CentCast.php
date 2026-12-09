<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use PromptEdit\Finance\Support\CreditFormatter;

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
     * Renders cents as a USD amount without a currency sign, e.g. 4673 =>
     * "46.73". Delegates to CreditFormatter so the cast and the ledger can
     * never drift apart in how they print the same number.
     */
    public static function formatCredits(?int $cents): string
    {
        return CreditFormatter::amount($cents);
    }
}
