<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Support\Credits;

use App\Models\Transaction;
use DateTimeInterface;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Finance\Support\Money\CreditFormatter;

/**
 * One ledger row, read as credit vocabulary.
 *
 * The row already carries everything the credits page shows: a signed amount and a
 * meta blob the Transaction model casts into TransactionMeta. This class names those
 * reads once, so a caller asks what a transaction *means* instead of reaching into
 * columns it has no business knowing, and the fallback rules live in a single place.
 *
 * The one rule worth stating: a movement has two independent signals, the type that
 * says why it happened and the amount that says which way the money went. An
 * adjustment is deliberately ambiguous in the enum, so its direction comes from the
 * sign, and so does a row whose type cannot be read at all - a ledger row has to stay
 * answerable even when it was written by something that never knew about this enum.
 */
final readonly class CreditTransaction
{
    public function __construct(private Transaction $transaction) {}

    public function type(): ?CreditTransactionType
    {
        return $this->transaction->meta->type;
    }

    public function generationId(): ?int
    {
        return $this->transaction->meta->generationId;
    }

    public function idempotencyKey(): ?string
    {
        return $this->transaction->meta->idempotencyKey;
    }

    public function description(): ?string
    {
        return $this->transaction->meta->description;
    }

    /**
     * bavix stores a withdrawal as a negative amount, so the ledger sum is the
     * balance and the row needs no sign flipping to be read back.
     */
    public function amountCents(): int
    {
        return $this->transaction->amount_int;
    }

    public function isDebit(): bool
    {
        $type = $this->type();

        if (! $type instanceof CreditTransactionType || $type->is(CreditTransactionType::Adjustment)) {
            return $this->amountCents() < 0;
        }

        return $type->isDebit();
    }

    public function isReversible(): bool
    {
        return $this->type()?->isReversible() ?? false;
    }

    public function label(): string
    {
        return $this->type()?->label() ?? 'Entry';
    }

    public function formattedAmount(): string
    {
        return CreditFormatter::signed($this->amountCents());
    }

    public function createdAt(): DateTimeInterface
    {
        return $this->transaction->created_at ?? now();
    }
}
