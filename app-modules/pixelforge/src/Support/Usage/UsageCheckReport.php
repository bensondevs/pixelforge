<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support\Usage;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use PromptEdit\Pixelforge\Models\UsageCheck;

/**
 * What the kept comparisons say about the days an operator is asking about.
 *
 * This reads `pixelforge_usage_checks` and nothing else - no request leaves the class. That is what lets
 * `DailySpendReport`'s promise stay true now that the spend page shows the provider's side of the money
 * at all: a page that fetched a bill while rendering would be slow, uncached, and blank for the install
 * that has no key. The fetching belongs to `pixelforge:reconcile-usage`, which runs on a schedule.
 *
 * Days with no row are absent rather than zero-filled. "The provider billed nothing that day" and "nobody
 * compared that day" are different statements, and only the second one is a reason to look again - a
 * table that reported agreement for every day would teach nobody to read the days that disagree.
 *
 * The money arrives with both spellings, exactly as `DailySpendReport` hands its own columns over: the
 * integer for anything a page adds up, the nine-decimal string for the cell a person reads. The drift
 * keeps the sign the command gave it - provider minus recorded - because which side is short is the
 * finding, not the size of it.
 */
final readonly class UsageCheckReport
{
    /**
     * @return array{lastCheckedAt: string|null, days: list<array<string, mixed>>}
     */
    public function for(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $checks = UsageCheck::query()
            ->whereBetween('date', [
                $from->timezone('UTC')->format('Y-m-d'),
                $to->timezone('UTC')->format('Y-m-d'),
            ])
            ->orderBy('date')
            ->get();

        $days = [];
        $lastCheckedAt = null;

        foreach ($checks as $check) {
            // The newest look, not the last row: a re-run over an old window revises a day that sorts
            // first, and a report dated by the day it happened to end on would understate how current
            // the numbers are.
            if (! $lastCheckedAt instanceof CarbonInterface || $check->checked_at->greaterThan($lastCheckedAt)) {
                $lastCheckedAt = $check->checked_at;
            }

            $days[] = [
                // The day as the table stores it: a bucket label, not an instant to be re-rendered in
                // whatever zone the browser is in.
                'date' => (string) $check->date,
                'providerGenerations' => $check->provider_generations,
                'providerCostNanodollars' => $check->provider_cost_nanodollars->toInt(),
                'providerCostUsd' => $check->provider_cost_nanodollars->toUsdString(9),
                'recordedCostNanodollars' => $check->recorded_cost_nanodollars->toInt(),
                'recordedCostUsd' => $check->recorded_cost_nanodollars->toUsdString(9),
                'driftNanodollars' => $check->drift_nanodollars->toInt(),
                'driftUsd' => $check->drift_nanodollars->toUsdString(9),
                'checkedAt' => $check->checked_at->format(DATE_ATOM),
            ];
        }

        return [
            'lastCheckedAt' => $lastCheckedAt?->format(DATE_ATOM),
            'days' => $days,
        ];
    }
}
