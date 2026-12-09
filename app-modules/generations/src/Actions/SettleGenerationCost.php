<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use PromptEdit\Finance\Actions\Wallet\CaptureCredits;
use PromptEdit\Finance\Actions\Wallet\ReleaseHold;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Finance\Support\Pricing\TokenPricer;
use PromptEdit\Generations\Models\Generation;

/**
 * Turns a finished generation into the money it owes and the money it is owed.
 *
 * Two numbers are decided here. What Pixelforge charged us is its own usage multiplied by the rates it
 * shipped with the generation - never today's price list, because a generation is billed at the rates
 * returned when it was created, and a week-old picture priced at current rates would be a different
 * transaction. What the user pays is that cost marked up and rounded up, so that a charge can round
 * against the user but never away from them.
 *
 * A hold is only ever a promise, which is why settling gives it back before taking anything. The two
 * ledger entries stay separate on purpose: netting them into one number would hide the difference this
 * app either over- or under-quoted, and that difference is the only evidence of whether the estimate is
 * calibrated. When the real cost overran the hold, the capture still runs at full value - the account is
 * allowed to go negative and the admin report says so, rather than the user quietly paying less than the
 * picture cost.
 *
 * Nothing here trusts the model it was handed. The row is re-read under a lock, and a row that already
 * carries a settled timestamp is left alone: the same finish can arrive from the wait loop, a webhook
 * delivery and the stale sync, and each of them is entitled to believe it got there first.
 */
final readonly class SettleGenerationCost
{
    public function __construct(
        private ReleaseHold $releaseHold,
        private CaptureCredits $captureCredits,
    ) {}

    public function __invoke(Generation $generation): void
    {
        DB::transaction(function () use ($generation): void {
            $row = Generation::query()
                ->whereKey($generation->getKey())
                ->lockForUpdate()
                ->first();

            if (! $row instanceof Generation || filled($row->settled_at)) {
                return;
            }

            $user = $row->user;

            if (! $user instanceof User) {
                return;
            }

            $cost = self::providerCost($row);

            $held = (int) $row->hold_cents;
            $key = $row->uuid;
            $id = (int) $row->getKey();

            // The hold always goes back, billable or not: it was taken against a picture that this row
            // now knows the answer to, and keeping it reserved would be charging for a guess.
            ($this->releaseHold)(
                user: $user,
                amountCents: $held,
                idempotencyKey: "{$key}:release",
                generationId: $id,
            );

            $cents = $cost->markup((int) config('finance.markup_percent'))->ceilToCents();

            if ($cents > 0) {
                ($this->captureCredits)(
                    user: $user,
                    amountCents: $cents,
                    idempotencyKey: "{$key}:capture",
                    generationId: $id,
                );
            }

            $row->forceFill([
                'provider_cost_nanodollars' => $cost,
                'charged_cents' => $cents > 0 ? $cents : null,
                'hold_released_at' => $held > 0 ? now() : null,
                'settled_at' => now(),
            ])->save();
        });
    }

    /**
     * What the provider's own numbers add up to, in the units it prices in.
     *
     * A generation that produced no image cost nothing by definition, whatever its usage counters say:
     * Pixelforge documents failures as unbilled, and a row that kept its token counts through a failure
     * would otherwise be billed for work the user never got.
     */
    private static function providerCost(Generation $row): NanoMoney
    {
        if (! $row->status->isBillable() || blank($row->usage) || blank($row->rates)) {
            return NanoMoney::zero();
        }

        return TokenPricer::cost(
            usage: $row->usage,
            rates: $row->rates,
        );
    }
}
