<?php

namespace App\Http\Requests\Credits;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The amount field on the buy-credits dialog.
 *
 * The band is the whole defence here. This build has no payment provider, so `credits.store` mints
 * the credits it is given - a route that accepted any integer would turn one mistyped keystroke into
 * either a free five-figure balance or a request that quietly charged nothing.
 *
 * The limits are stated rather than read from config because they are this request's own policy:
 * `finance.purchase_presets` lists the buttons the dialog shows, and the band around them is what the
 * server will accept for a typed amount, so the two answer different questions and may drift apart.
 */
class PurchaseCreditsRequest extends FormRequest
{
    /** $1.00 - the smallest top-up worth a ledger row. */
    public const MINIMUM_CENTS = 100;

    /** $1,000 - the largest amount a self-service button should be able to mint. */
    public const MAXIMUM_CENTS = 100_000;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'amount_cents' => [
                'required',
                'integer',
                'min:' . self::MINIMUM_CENTS,
                'max:' . self::MAXIMUM_CENTS,
            ],
        ];
    }

    public function amountCents(): int
    {
        return (int) $this->validated('amount_cents');
    }
}
