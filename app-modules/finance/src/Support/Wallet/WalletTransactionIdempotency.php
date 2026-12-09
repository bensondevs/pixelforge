<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Wallet;

use App\Models\Transaction;
use Bavix\Wallet\Enums\TransactionType;
use Bavix\Wallet\Models\Wallet;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * "Have we already recorded this movement?" answered from the ledger itself.
 *
 * Ported from egonixlab's payments module: instead of a second idempotency
 * table, the key rides along in the transaction meta and a replay is detected
 * before the deposit/withdraw is attempted. Webhook redeliveries and retried
 * jobs then cost nothing.
 *
 * Queries go through App\Models\Transaction, so the same cast that reads the meta
 * column for the credits page is what understands `meta->idempotency_key` here.
 */
final readonly class WalletTransactionIdempotency
{
    /** How long a held lock survives if the process dies before releasing it. */
    private const int LOCK_SECONDS = 10;

    /** How long a replaying caller waits for the in-flight write to finish. */
    private const int WAIT_SECONDS = 10;

    public function exists(Wallet $wallet, string $idempotencyKey, ?TransactionType $transactionType = null): bool
    {
        return $this->query($wallet, $idempotencyKey, $transactionType)->exists();
    }

    public function doesntExist(Wallet $wallet, string $idempotencyKey, ?TransactionType $transactionType = null): bool
    {
        return $this->query($wallet, $idempotencyKey, $transactionType)->doesntExist();
    }

    public function find(Wallet $wallet, string $idempotencyKey, ?TransactionType $transactionType = null): ?Transaction
    {
        return $this->query($wallet, $idempotencyKey, $transactionType)->first();
    }

    /**
     * Runs $once only when this key has not been recorded yet.
     *
     * The exists-check and the write are held in a per-key lock, because a
     * redelivered webhook and a retried job can otherwise both read "not seen
     * yet" and charge the same generation twice. Returns null when the entry
     * already exists, so callers can tell a replay apart from a real movement.
     */
    public function once(
        Wallet $wallet,
        string $idempotencyKey,
        TransactionType $transactionType,
        Closure $once,
    ): mixed {
        $name = "wallet:{$wallet->getKey()}:{$transactionType->value}:{$idempotencyKey}";

        return Cache::lock($name, self::LOCK_SECONDS)->block(
            seconds: self::WAIT_SECONDS,
            callback: fn () => $this->exists($wallet, $idempotencyKey, $transactionType)
                ? null
                : $once(),
        );
    }

    /**
     * @return Builder<Transaction>
     */
    private function query(Wallet $wallet, string $idempotencyKey, ?TransactionType $transactionType): Builder
    {
        return Transaction::query()
            ->whereBelongsTo($wallet, relationshipName: 'wallet')
            ->where(
                column: 'meta->idempotency_key',
                operator: $idempotencyKey,
            )
            ->when(
                $transactionType instanceof TransactionType,
                callback: fn (Builder $query) => $query->where('type', $transactionType),
            );
    }
}
