<?php

namespace App\Models;

use Bavix\Wallet\Models\Transaction as BavixTransaction;
use Override;
use PromptEdit\Finance\Support\CreditTransaction;

/**
 * The ledger row, read the way this app actually uses it.
 *
 * Only the meta column differs: bavix casts it to a plain array, which left every
 * reader digging out the business type with data_get(). config/wallet.php points
 * wallet.transaction.model here, so the package's own relations and repository
 * produce this class too, and #[Fillable] plus #[ObservedBy] are inherited.
 *
 * @property TransactionMeta $meta
 */
final class Transaction extends BavixTransaction
{
    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        // array_merge and not the + operator, because the parent already lists
        // 'meta' => 'json' and the subclass has to win that key.
        return array_merge(parent::casts(), [
            'meta' => TransactionMeta::class,
        ]);
    }

    /**
     * The credit vocabulary of this row, read once.
     */
    public function credit(): CreditTransaction
    {
        return new CreditTransaction($this);
    }

    /**
     * Narrows a transaction bavix created for us.
     *
     * deposit(), withdraw() and friends are typed against the package's own model,
     * yet the container hands back this class, so the usual path costs an instanceof.
     * The fallback rebuilds an in-memory twin from the loaded attributes instead of
     * querying it again, and keeps the row marked as existing so it can never be
     * inserted a second time.
     */
    public static function resolve(BavixTransaction $transaction): self
    {
        if ($transaction instanceof self) {
            return $transaction;
        }

        return (new self)->newFromBuilder(
            $transaction->getAttributes(),
            $transaction->getConnectionName(),
        );
    }
}
