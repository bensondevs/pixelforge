<?php

declare(strict_types=1);

namespace PromptEdit\Finance\DataTransferObjects;

use App\Models\Transaction;
use DateTimeInterface;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Finance\Support\CreditFormatter;

/**
 * One row of the user's credit history, ready for the credits page.
 *
 * The package stores a signed minor-unit amount plus a free-form meta blob, and
 * the Transaction model casts that blob into a TransactionMeta; this flattens both
 * into what the UI actually shows, so no Vue file has to know that bavix puts the
 * business type in `meta.type`.
 */
final readonly class CreditLedgerEntry
{
    public function __construct(
        public int $id,
        public ?CreditTransactionType $type,
        public int $amountCents,
        public ?int $generationId,
        public ?string $description,
        public string $label,
        public string $formattedAmount,
        public DateTimeInterface $createdAt,
    ) {}

    public static function fromTransaction(Transaction $transaction): self
    {
        $meta = $transaction->meta;
        $amountCents = $transaction->amount_int;

        return new self(
            id: $transaction->getKey(),
            type: $type = $meta->type,
            amountCents: $amountCents,
            generationId: $meta->generationId,
            description: $meta->description,
            label: $type?->label() ?? 'Entry',
            formattedAmount: CreditFormatter::signed($amountCents),
            createdAt: $transaction->created_at ?? now(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type?->value,
            'label' => $this->label,
            'amountCents' => $this->amountCents,
            'formattedAmount' => $this->formattedAmount,
            'generationId' => $this->generationId,
            'description' => $this->description,
            'createdAt' => $this->createdAt->format(DATE_ATOM),
        ];
    }
}
