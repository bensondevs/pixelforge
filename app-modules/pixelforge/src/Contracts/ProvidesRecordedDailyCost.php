<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Contracts;

use Carbon\CarbonImmutable;

/**
 * What this installation has recorded spending, per UTC day.
 *
 * The reconciliation command needs the local half of a comparison whose provider half comes from
 * `GET /v1/usage`, and the local half lives in another module's tables. Asking for it through an
 * interface keeps that command written once: Phase 3 binds the ledger query and gets drift numbers,
 * and until then the binding below reports that nothing has been recorded, which is the truth rather
 * than a zero.
 */
interface ProvidesRecordedDailyCost
{
    /**
     * Nanodollars billed to this installation on each UTC day of the window.
     *
     * Days without records are absent rather than zero: the difference between "nothing happened" and
     * "nothing has been counted yet" is the whole point of a reconciliation. Keys are `Y-m-d`, the
     * same shape the provider uses, so the two sides line up without a translation step.
     *
     * @return array<string, int>
     */
    public function dailyNanodollars(CarbonImmutable $from, CarbonImmutable $to): array;
}
