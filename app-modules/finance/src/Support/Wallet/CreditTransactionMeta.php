<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Wallet;

use App\Models\TransactionMeta;
use PromptEdit\Finance\Enums\CreditTransactionType;

/**
 * The shape every credit ledger entry's meta column has.
 *
 * App\Models\TransactionMeta owns the key names now, because it is also what reads
 * the column back: a writer can no longer drift from a reader, and the idempotency
 * lookup, the credits page and the integrity command still agree on one place.
 */
final class CreditTransactionMeta
{
    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function build(
        CreditTransactionType $type,
        string $idempotencyKey,
        ?int $generationId = null,
        ?string $description = null,
        array $extra = [],
    ): array {
        $meta = new TransactionMeta(
            type: $type,
            idempotencyKey: $idempotencyKey,
            generationId: $generationId,
            description: $description,
            extra: $extra,
        );

        return $meta->toArray();
    }
}
