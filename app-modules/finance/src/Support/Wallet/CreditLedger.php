<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Wallet;

use App\Models\User;
use App\Scopes\Confirmed;
use Bavix\Wallet\Models\Transaction;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Database\Eloquent\Builder;
use PromptEdit\Finance\DataTransferObjects\CreditLedgerEntry;
use PromptEdit\Finance\Enums\CreditTransactionType;

/**
 * Reads a user's credit history out of the wallet ledger.
 *
 * Mirrors egonixlab's per-module ledger readers (AffiliatorWalletLedger,
 * CustomerPointsLedger): the query is scoped to the wallet id, and the business
 * meaning is decoded from meta instead of a second table.
 */
final class CreditLedger
{
    public function __construct(
        private readonly CreditBalanceWallet $creditBalanceWallet,
    ) {}

    /**
     * @return Builder<Transaction>
     */
    public function query(User $user): Builder
    {
        $wallet = $this->creditBalanceWallet->wallet($user);

        return Transaction::query()
            ->where('wallet_id', $wallet->getKey());
    }

    /**
     * @return list<CreditLedgerEntry>
     */
    public function entries(User $user, ?int $limit = null): array
    {
        $query = $this->query($user)
            ->tap(new Confirmed)
            ->latest('id');

        if ($limit !== null) {
            $query->limit($limit);
        }

        return array_values($query->get()
            ->map(static fn (Transaction $transaction): CreditLedgerEntry => CreditLedgerEntry::fromTransaction($transaction))
            ->all());
    }

    /**
     * bavix already stores withdrawals as negative amounts, so the ledger sum is
     * the balance and the entry amount needs no sign flipping here.
     */
    public function signedAmount(Transaction $transaction): int
    {
        return (int) $transaction->amount;
    }

    public function typeOf(Transaction $transaction): ?CreditTransactionType
    {
        return CreditTransactionType::tryFrom((string) data_get($transaction->meta, 'type'));
    }

    public function generationId(Transaction $transaction): ?int
    {
        $generationId = data_get($transaction->meta, 'generation_id');

        return is_numeric($generationId) ? (int) $generationId : null;
    }

    /**
     * Credits withdrawn as a hold that have not been given back yet.
     */
    public function reservedCents(User $user): int
    {
        $held = abs((int) $this->sumByType($user, CreditTransactionType::Hold));
        $released = (int) $this->sumByType($user, CreditTransactionType::HoldRelease);

        return max(0, $held - $released);
    }

    /**
     * What the user has actually been charged for finished generations.
     */
    public function capturedCents(User $user): int
    {
        return abs((int) $this->sumByType($user, CreditTransactionType::Capture));
    }

    private function sumByType(User $user, CreditTransactionType $type): int|string|float
    {
        return $this->query($user)
            ->tap(new Confirmed)
            ->where('meta->type', $type->value)
            ->sum('amount');
    }

    public function wallet(User $user): Wallet
    {
        return $this->creditBalanceWallet->wallet($user);
    }
}
