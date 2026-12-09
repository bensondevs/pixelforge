<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use PromptEdit\Finance\Support\Money\CreditFormatter;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;

/**
 * What this installation charged, and what it paid, for the days an operator asks about.
 *
 * Every number comes from the `generations` rows alone - `charged_cents` is what left a user's wallet
 * and `provider_cost_nanodollars` is what the provider's own response said it cost. Nothing here calls
 * Pixelforge: the comparison against `GET /v1/usage` is `pixelforge:reconcile-usage`'s job, and a
 * report that quietly fetched a bill while rendering a page would be slow, uncached and impossible to
 * read offline.
 *
 * The day a row belongs to is `RecordedDailyGenerationCost::DAY` rather than a second spelling of the
 * same expression, because these two queries answer one question from two sides. Any other bucketing
 * would make the report and the reconciliation disagree about which day spend fell on, and a
 * third-of-the-month drift between them is exactly the mistake the fallback to `created_at` exists to
 * avoid.
 *
 * Only succeeded rows count. A failed generation had its hold released and nothing captured, so it
 * appears in neither column; a running one is not finished spending yet. A succeeded row whose provider
 * cost never arrived contributes its charge against no cost - which is why this table reads beside the
 * reconcile command rather than instead of it.
 */
final readonly class DailySpendReport
{
    /**
     * The summed columns every row needs, spelled once so all three queries can be read together.
     *
     * Aliased away from the columns they sum, so nothing in these three queries can be read two ways: the
     * per-user query joins `users` beside `generations`, and an aggregate spelled like a real column on
     * either table would leave a reader - or an ORDER BY, which resolves aliases first - guessing which
     * one it had just sorted.
     */
    private const AGGREGATES = 'count(*) as generation_count, '
        . 'coalesce(sum(charged_cents), 0) as charged_cents_total, '
        . 'coalesce(sum(provider_cost_nanodollars), 0) as nanodollars_total';

    /**
     * One row per UTC day in the window that has spend, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function days(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values(array_map(
            static fn (Generation $row): array => [
                'date' => (string) $row->getAttribute('day'),
            ] + self::fromRow($row),
            self::windowed($from, $to)
                ->selectRaw(self::AGGREGATES . ', ' . RecordedDailyGenerationCost::DAY . ' as day')
                ->groupByRaw(RecordedDailyGenerationCost::DAY)
                ->orderBy('day')
                ->get()
                ->all(),
        ));
    }

    /**
     * One row per user with spend in the window, the biggest bill first.
     *
     * Ties break on the user id so the table cannot shuffle between two reloads of the same page.
     *
     * @return list<array<string, mixed>>
     */
    public function users(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values(array_map(
            static fn (Generation $row): array => [
                'id' => (int) $row->getAttribute('user_id'),
                'name' => (string) $row->getAttribute('name'),
                'email' => (string) $row->getAttribute('email'),
            ] + self::fromRow($row),
            self::windowed($from, $to)
                ->join('users', 'users.id', '=', 'generations.user_id')
                ->selectRaw(self::AGGREGATES . ', generations.user_id as user_id, users.name as name, users.email as email')
                ->groupBy('generations.user_id', 'users.name', 'users.email')
                ->orderByDesc('charged_cents_total')
                ->orderBy('generations.user_id')
                ->get()
                ->all(),
        ));
    }

    /**
     * The window as a whole, in the same shape as a day row minus the date.
     *
     * Summed from the rows rather than added up out of `days()`: rounding the window's cost once and
     * then taking the margin from it is the only version that cannot disagree with the two tables above
     * it by a cent per day.
     *
     * @return array<string, mixed>
     */
    public function totals(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $row = self::windowed($from, $to)
            ->selectRaw(self::AGGREGATES)
            ->first();

        return $row === null ? self::money(0, 0, 0) : self::fromRow($row);
    }

    /**
     * The rows that answer for the window: settled, successful, inside the UTC days asked for.
     *
     * @return Builder<Generation>
     */
    private static function windowed(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Generation::query()
            ->where('status', GenerationStatus::Succeeded->value)
            ->whereRaw(
                RecordedDailyGenerationCost::DAY . ' between ? and ?',
                [
                    $from->timezone('UTC')->format('Y-m-d'),
                    $to->timezone('UTC')->format('Y-m-d'),
                ],
            );
    }

    /**
     * The three summed columns, read off one hydrated row.
     *
     * @return array<string, mixed>
     */
    private static function fromRow(Generation $row): array
    {
        return self::money(
            (int) $row->getAttribute('generation_count'),
            (int) $row->getAttribute('charged_cents_total'),
            (int) $row->getAttribute('nanodollars_total'),
        );
    }

    /**
     * The three money columns, each with the string a page can print beside it.
     *
     * Two money spellings live in one row on purpose, because two already live in the app: a cent amount
     * is formatted by `CreditFormatter`, which puts the currency sign on ('$0.21'), while a nanodollar
     * amount is formatted by `NanoMoney::toUsdString()`, which does not ('4.100000000') - exactly how
     * `GenerationPresenter` and `PriceEstimate` hand the same pair to the page.
     *
     * The margin rounds the window's cost up rather than each row's, so a day of three $0.055370000
     * generations reports 17 cents of cost, not 18: rounding every row up before adding would claim this
     * app made less than it did. Ceil is still the conservative direction - the margin can only be
     * understated, never invented.
     *
     * @return array<string, mixed>
     */
    private static function money(int $generations, int $chargedCents, int $nanodollars): array
    {
        $profitCents = $chargedCents - NanoMoney::of($nanodollars)->ceilToCents();

        return [
            'generations' => $generations,
            'chargedCents' => $chargedCents,
            'charged' => CreditFormatter::usd($chargedCents),
            'providerCostNanodollars' => $nanodollars,
            'providerCostUsd' => NanoMoney::of($nanodollars)->toUsdString(9),
            'profitCents' => $profitCents,
            'profit' => CreditFormatter::usd($profitCents),
        ];
    }
}
