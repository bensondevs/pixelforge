<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Wallet;

use PromptEdit\Finance\Enums\CreditTransactionType;

/**
 * The shape every credit ledger entry's meta column has.
 *
 * Keeping it in one place means the idempotency lookup, the credits page and
 * the integrity command all agree on where the business type lives.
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
        return array_filter([
            'type' => $type->getKey(),
            'idempotency_key' => $idempotencyKey,
            'generation_id' => $generationId,
            'description' => $description,
            ...$extra,
        ], static fn (mixed $value): bool => filled($value));
    }
}
