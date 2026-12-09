<?php

namespace App\Models\Casts;

use App\Models\TransactionMeta;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Turns the transactions.meta column into a TransactionMeta and back.
 *
 * The write side accepts the shapes that actually reach it: the array bavix hands
 * over when a deposit is recorded, the JSON string the bulk-insert path encodes for
 * itself, and the object a caller builds directly.
 *
 * @implements CastsAttributes<TransactionMeta, array<string, mixed>|string|TransactionMeta|null>
 */
final class TransactionMetaCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): TransactionMeta
    {
        return TransactionMeta::fromRaw($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $meta = TransactionMeta::fromRaw($value)->toArray();

        return $meta === [] ? null : json_encode($meta, JSON_THROW_ON_ERROR);
    }
}
