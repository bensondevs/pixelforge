<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support\Usage;

use Carbon\CarbonImmutable;
use PromptEdit\Pixelforge\Models\UsageCheck;

/**
 * Keeps the day rows a reconciliation already worked out, one per UTC day, revised rather than appended.
 *
 * The command diffed the provider's bill against this installation's records in order to print them;
 * writing the same numbers down is a different job, and it lives here so `pixelforge:reconcile-usage`
 * stays a reporter that can be read on a terminal. Nothing is recomputed on the way in: a second
 * subtraction would be a second answer to the question this table exists to settle.
 *
 * An upsert keyed on `date` is the whole point of the class. The provider restates usage rows and the
 * local ledger gets backfilled, so re-running over a window is the normal case, and a table that grew a
 * second row per day would make every sum over it wrong without looking wrong.
 *
 * Writes go through the query builder, which skips the model's casts, so the money and the token map are
 * already spelled the way the columns hold them: integers, and json for the four billed counts.
 */
final readonly class UsageCheckRecorder
{
    /**
     * The columns a second look at the same day may change.
     *
     * `date` is the key and `created_at` is the first time this day was ever compared, so neither belongs
     * here; everything else describes what the two sides said as of `checked_at`.
     */
    private const array REVISED = [
        'provider_generations',
        'provider_cost_nanodollars',
        'recorded_cost_nanodollars',
        'drift_nanodollars',
        'provider_tokens',
        'checked_at',
        'updated_at',
    ];

    /**
     * @param  list<array<string, mixed>>  $rows  the command's diffed day rows
     * @return int the number of utc days this run reported on
     */
    public function __invoke(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        // One timestamp for the whole run: two days compared in the same pass should not claim they were
        // looked at two milliseconds apart.
        $checkedAt = CarbonImmutable::now('UTC')->toDateTimeString();

        // The statement's own count is rows affected, which a MySQL driver gives as two for a day it
        // revised - so the number worth returning is the one this run actually had opinions about.
        UsageCheck::query()->upsert(
            array_map(
                static fn (array $row): array => [
                    'date' => (string) $row['date'],
                    'provider_generations' => (int) $row['generations'],
                    'provider_cost_nanodollars' => (int) $row['provider_cost_nanodollars'],
                    'recorded_cost_nanodollars' => (int) $row['recorded_cost_nanodollars'],
                    'drift_nanodollars' => (int) $row['drift_nanodollars'],
                    'provider_tokens' => isset($row['provider_tokens'])
                        ? (string) json_encode($row['provider_tokens'], JSON_THROW_ON_ERROR)
                        : null,
                    'checked_at' => $checkedAt,
                    'created_at' => $checkedAt,
                    'updated_at' => $checkedAt,
                ],
                $rows,
            ),
            ['date'],
            self::REVISED,
        );

        return count($rows);
    }
}
