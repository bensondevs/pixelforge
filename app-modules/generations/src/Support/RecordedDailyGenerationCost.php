<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Support;

use Carbon\CarbonImmutable;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Pixelforge\Contracts\ProvidesRecordedDailyCost;

/**
 * What this installation wrote down, per UTC day, for the reconcile command to disagree with.
 *
 * `pixelforge:reconcile-usage` was written against this contract and bound to a null object that
 * reported "nothing recorded" - true in Phase 2, false from the moment a generation table existed. The
 * module that owns the table owns the query, and the command gains drift numbers without being touched.
 *
 * The summed column is `provider_cost_nanodollars`, not `charged_cents`. A bill is compared with a bill:
 * the markup this app adds on top is a pricing decision of ours, and reconciling it against Pixelforge's
 * invoice would report drift on every day the site was used, forever, which would train nobody to read
 * the command.
 *
 * A day is grouped on the moment the provider says the generation *finished*, falling back to when the
 * row was written only for the rows that never got a provider timestamp. Usage rows are keyed by the
 * billed day, so comparing on any other day would move spend across the boundary and invent a
 * difference.
 */
final readonly class RecordedDailyGenerationCost implements ProvidesRecordedDailyCost
{
    /**
     * The utc day a generation is counted on, as SQL.
     *
     * Written out once because the select, the filter and the grouping have to name the same expression,
     * and a third spelling that drifted from the other two would misplace spend rather than show it. It
     * is public because `DailySpendReport` groups by it too: the spend page and this reconciliation answer
     * the same question from two sides, so a day boundary they disagreed on would look like drift in the
     * bill rather than drift in the query.
     *
     * Both columns are qualified with the table for the same reason: the report joins `users`, which has a
     * `created_at` of its own, and an unqualified name would make that query fail on the spot.
     */
    public const DAY = 'date(coalesce(generations.completed_at, generations.created_at))';

    /**
     * @return array<string, int>
     */
    public function dailyNanodollars(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = Generation::query()
            ->selectRaw(self::DAY . ' as day, sum(provider_cost_nanodollars) as nanodollars')
            ->where('status', GenerationStatus::Succeeded->value)
            ->whereNotNull('provider_cost_nanodollars')
            ->whereRaw(
                self::DAY . ' between ? and ?',
                [$from->timezone('UTC')->format('Y-m-d'), $to->timezone('UTC')->format('Y-m-d')],
            )
            ->groupByRaw(self::DAY)
            ->orderBy('day')
            ->get();

        $days = [];

        foreach ($rows as $row) {
            // Days with no records stay absent rather than becoming zero, because the command reads a
            // missing key as "this side never mentioned that day" - which is the difference between an
            // idle day and a bill nobody wrote down.
            $days[(string) $row->getAttribute('day')] = (int) $row->getAttribute('nanodollars');
        }

        return $days;
    }
}
