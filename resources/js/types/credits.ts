/**
 * The six `CreditTransactionType` cases, kept in step with
 * `PromptEdit\Finance\Enums\CreditTransactionType`.
 *
 * A `hold` takes money out and a `hold_release` puts it back when the generation failed; a
 * `capture` is the hold turning into a real charge. A `signup` credit is the starter balance a
 * brand new account is opened with, which is not a purchase and so is not a `top_up`.
 */
export type CreditTransactionType =
    | 'hold'
    | 'hold_release'
    | 'capture'
    | 'top_up'
    | 'signup'
    | 'adjustment';

/**
 * `UserCreditBalance::toSharedArray()` - the wallet as the sidebar and the generate page read it.
 *
 * `balanceCents` is already available to spend, which means it excludes whatever an in-flight
 * generation is holding; `reservedCents` is that held amount on its own, not a second pool.
 * `low` is decided server-side against `finance.low_balance_cents`, so no page compares numbers.
 */
export type CreditBalance = {
    balanceCents: number;
    formatted: string;
    low: boolean;
    reservedCents: number;
};

/**
 * One row of `CreditLedgerEntry::toArray()`, newest first.
 *
 * `formattedAmount` is already signed by `amountCents` - `CreditFormatter::signed()` - so a top-up
 * reads '+$25.00' and a charge '-$0.47' without the page looking at the integer or picking a colour.
 * `type` is null when the transaction's meta names no credit type this app recognizes; the server
 * still labels such a row 'Entry', so a page never has to render an unknown type.
 */
export type CreditLedgerItem = {
    id: number;
    type: CreditTransactionType | null;
    label: string;
    amountCents: number;
    formattedAmount: string;
    generationId: number | null;
    description: string | null;
    createdAt: string;
};
