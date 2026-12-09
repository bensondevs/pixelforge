<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Credits;

use App\Models\Transaction;
use App\Models\User;
use App\Scopes\Confirmed;
use App\Scopes\Meta;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Database\Eloquent\Builder;
use PromptEdit\Finance\DataTransferObjects\CreditLedgerEntry;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Finance\Support\Wallet\CreditBalanceWallet;

/**
 * One user's credit history, read.
 *
 * The account is fixed for the lifetime of this object, so nothing can ask about one
 * user and render another's rows, and every read is argument-free: the user goes in
 * once, at construction, instead of into each method again.
 *
 * query() is the seam for anything not named here. It hands back an unscoped Builder
 * over the wallet's rows, so a caller can tap(new Confirmed), filter a meta key through
 * tap(new Meta(...)) or count without this class growing a method per report.
 */
final readonly class UserCreditLedger
{
    public function __construct(
        private User $user,
        private CreditBalanceWallet $creditBalanceWallet,
    ) {}

    public static function for(User $user): self
    {
        return new self($user, app(CreditBalanceWallet::class));
    }

    /**
     * @return Builder<Transaction>
     */
    public function query(): Builder
    {
        return Transaction::query()->whereBelongsTo($this->wallet());
    }

    /**
     * @return list<CreditLedgerEntry>
     */
    public function entries(?int $limit = null): array
    {
        return array_values($this->query()
            ->tap(new Confirmed)
            ->latest('id')
            ->when(filled($limit), static fn (Builder $query): Builder => $query->limit($limit))
            ->get()
            ->map(static fn (Transaction $transaction): CreditLedgerEntry => CreditLedgerEntry::fromTransaction($transaction))
            ->all());
    }

    /**
     * Credits withdrawn as a hold that have not been given back yet.
     */
    public function reservedCents(): int
    {
        $held = abs((int) $this->sumByType(CreditTransactionType::Hold));
        $released = (int) $this->sumByType(CreditTransactionType::HoldRelease);

        return max(0, $held - $released);
    }

    /**
     * What the user has actually been charged for finished generations.
     */
    public function capturedCents(): int
    {
        return abs((int) $this->sumByType(CreditTransactionType::Capture));
    }

    private function wallet(): Wallet
    {
        return once(fn (): Wallet => $this->creditBalanceWallet->wallet($this->user));
    }

    private function sumByType(CreditTransactionType $type): int | string | float
    {
        return $this->query()
            ->tap(new Confirmed)
            ->tap(new Meta('type', $type))
            ->sum('amount');
    }
}
