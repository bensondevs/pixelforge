<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use PromptEdit\Finance\Support\Money\CreditFormatter;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Scopes\InProgress;

/**
 * The one way this app asks "what has this user generated?".
 *
 * The history page, the credits page, the dashboard and the admin's per-user view all need the same two
 * numbers - the rows on this page and how much they cost - and they need them to agree. Putting every
 * read behind one class with one private filter is what guarantees that: a page that listed five
 * generations and reported a total from all fifty is the kind of bug that looks like a billing error.
 *
 * Statuses are passed as enums, never as raw strings, so a filter that stopped matching cannot fail
 * silently into "no rows". Money leaves as an integer of cents beside the string `CreditFormatter`
 * writes, the same pair the rest of the app hands a page.
 *
 * The dashboard reads count in SQL rather than in PHP. Conditional aggregation over one pass - not a
 * `where('status', ...)->count()` per number - is what keeps a KPI strip from being six queries that can
 * each describe a slightly different moment, and the window filter is the spend report's own day
 * expression, so a day on the dashboard cannot drift away from a day an operator reads beside it.
 */
final readonly class UserGenerationQuery
{
    /**
     * The UTC day a row falls on, as the one SQL fragment this class and the spend report share.
     *
     * Spelled once and reused rather than written again here, because "which day was that" has to have
     * exactly one answer in this app: the report, the reconciliation and the dashboard's chart all group
     * the same rows, and a second spelling that drifted would misplace spend across a midnight.
     */
    private const string WINDOW = RecordedDailyGenerationCost::DAY . ' between ? and ?';

    /**
     * @param  list<GenerationStatus>|null  $statuses  null or empty for every state this user has reached
     * @return LengthAwarePaginator<int, Generation>
     */
    public function paginate(User $user, ?array $statuses = null, int $perPage = 20): LengthAwarePaginator
    {
        return self::newestFirst($this->filtered($user, $statuses))->paginate($perPage);
    }

    /**
     * What the filtered set actually cost, in cents - unsettled rows contribute nothing.
     *
     * @param  list<GenerationStatus>|null  $statuses
     */
    public function chargedCents(User $user, ?array $statuses = null): int
    {
        return (int) $this->filtered($user, $statuses)->sum('charged_cents');
    }

    /**
     * One row per UTC day in the window, oldest first, idle days included as zeros.
     *
     * The zero-fill is the point. A chart built straight out of the grouped query would draw three
     * columns for a fourteen-day window and read as a busy fortnight to anyone who did not notice the
     * missing days, so the days come from the window rather than from the rows.
     *
     * @return list<array{date: string, succeeded: int, failed: int, chargedCents: int, charged: string}>
     */
    public function dailyActivity(User $user, CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$select, $bindings] = self::tally();

        $byDay = [];

        foreach ($this->windowed($user, $from, $to)
            ->selectRaw(RecordedDailyGenerationCost::DAY . ' as day, ' . $select, $bindings)
            ->groupByRaw(RecordedDailyGenerationCost::DAY)
            ->get() as $row) {
            $byDay[(string) $row->getAttribute('day')] = self::counts($row);
        }

        $idle = ['succeeded' => 0, 'failed' => 0, 'chargedCents' => 0];
        $activity = [];

        // Days compared as their own `Y-m-d` labels rather than as instants: the window is a span of
        // calendar days, and an instant comparison would let a sub-day `from` decide the row count.
        for ($day = $from->timezone('UTC'), $last = $to->timezone('UTC')->format('Y-m-d'); $day->format('Y-m-d') <= $last; $day = $day->addDay()) {
            $key = $day->format('Y-m-d');
            $counts = $byDay[$key] ?? $idle;

            $activity[] = [
                'date' => $key,
                ...$counts,
                'charged' => CreditFormatter::usd($counts['chargedCents']),
            ];
        }

        return $activity;
    }

    /**
     * What a window held and what it cost; no bounds means the whole account.
     *
     * `running` counts the states that may still move, which is the same set the `InProgress` scope keeps
     * a query to, so the KPI strip and the in-flight list can never disagree about what is in flight.
     *
     * @return array{generations: int, succeeded: int, failed: int, running: int, chargedCents: int, charged: string}
     */
    public function totals(User $user, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        [$select, $bindings] = self::tally();

        $row = $this->windowed($user, $from, $to)->selectRaw($select, $bindings)->first();

        return $row === null
            ? self::money(0, 0, 0, 0, 0)
            : self::money(
                (int) $row->getAttribute('generation_count'),
                (int) $row->getAttribute('succeeded_count'),
                (int) $row->getAttribute('failed_count'),
                (int) $row->getAttribute('running_count'),
                (int) $row->getAttribute('charged_cents_total'),
            );
    }

    /**
     * The account as a whole, for the "nothing here yet" decision a page has to make honestly.
     *
     * `lastAskedAt` is when the newest row was written, not when it finished: a page that said "last
     * generated" about a row still running would be describing an event that has not happened. It comes
     * off a hydrated model rather than out of `max(created_at)` because an aggregate hands back whatever
     * date spelling the driver chose, while the model's cast is what every other timestamp here uses.
     *
     * @return array{generations: int, chargedCents: int, charged: string, lastAskedAt: string|null}
     */
    public function lifetime(User $user): array
    {
        $row = $this->filtered($user, null)
            ->selectRaw('count(*) as generation_count, coalesce(sum(generations.charged_cents), 0) as charged_cents_total')
            ->first();

        $cents = $row === null ? 0 : (int) $row->getAttribute('charged_cents_total');

        return [
            'generations' => $row === null ? 0 : (int) $row->getAttribute('generation_count'),
            'chargedCents' => $cents,
            'charged' => CreditFormatter::usd($cents),
            'lastAskedAt' => self::newestFirst($this->filtered($user, null))->first()?->created_at?->format(DATE_ATOM),
        ];
    }

    /**
     * The newest rows whatever state they are in, newest first - a gallery, not a queue.
     *
     * @return list<Generation>
     */
    public function recent(User $user, int $limit = 8): array
    {
        return array_values(self::newestFirst($this->filtered($user, null))->limit($limit)->get()->all());
    }

    /**
     * The rows that may still move, newest first - the list a page polls.
     *
     * @return list<Generation>
     */
    public function running(User $user, int $limit = 5): array
    {
        return array_values(self::newestFirst($this->filtered($user, null)->tap(new InProgress))->limit($limit)->get()->all());
    }

    /**
     * The tally's select list and the bindings its placeholders expect, in one pair so the values cannot
     * be handed to the wrong `case`.
     *
     * Conditional aggregation rather than `count(*) filter (where ...)`, which MySQL does not speak, and
     * every column is `coalesce`d because a window with no rows at all sums to null, not to zero - and a
     * page would have to guess which of the two it was looking at.
     *
     * The select list is annotated `literal-string` because that is the whole reason it is built here
     * rather than at a call site: every character of it comes from this class and the status enum, and no
     * request ever reaches it.
     *
     * @return array{0: literal-string, 1: list<string>}
     */
    private static function tally(): array
    {
        $inProgress = array_map(
            static fn (GenerationStatus $status): string => $status->value,
            GenerationStatus::inProgressCases(),
        );

        return [
            'count(*) as generation_count'
                . ', coalesce(sum(case when generations.status = ? then 1 else 0 end), 0) as succeeded_count'
                . ', coalesce(sum(case when generations.status = ? then 1 else 0 end), 0) as failed_count'
                . ', coalesce(sum(case when generations.status in ('
                . implode(', ', array_fill(0, count($inProgress), '?'))
                . ') then 1 else 0 end), 0) as running_count'
                . ', coalesce(sum(generations.charged_cents), 0) as charged_cents_total',
            [
                GenerationStatus::Succeeded->value,
                GenerationStatus::Failed->value,
                ...$inProgress,
            ],
        ];
    }

    /**
     * The three counted columns of a grouped day, without the money string - which is written once per
     * day row, from the cents, in `dailyActivity()`.
     *
     * @return array{succeeded: int, failed: int, chargedCents: int}
     */
    private static function counts(Generation $row): array
    {
        return [
            'succeeded' => (int) $row->getAttribute('succeeded_count'),
            'failed' => (int) $row->getAttribute('failed_count'),
            'chargedCents' => (int) $row->getAttribute('charged_cents_total'),
        ];
    }

    /**
     * A tally in the shape a page prints, with the cents beside the text.
     *
     * @return array{generations: int, succeeded: int, failed: int, running: int, chargedCents: int, charged: string}
     */
    private static function money(int $generations, int $succeeded, int $failed, int $running, int $chargedCents): array
    {
        return [
            'generations' => $generations,
            'succeeded' => $succeeded,
            'failed' => $failed,
            'running' => $running,
            'chargedCents' => $chargedCents,
            'charged' => CreditFormatter::usd($chargedCents),
        ];
    }

    /**
     * The newest row first, ties broken on the id so two reloads of the same page cannot shuffle.
     *
     * @param  Builder<Generation>  $query
     * @return Builder<Generation>
     */
    private static function newestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * This user's rows inside a UTC window - or all of them, when no window was given.
     *
     * @return Builder<Generation>
     */
    private function windowed(User $user, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        $query = $this->filtered($user, null);

        if (! $from instanceof CarbonImmutable || ! $to instanceof CarbonImmutable) {
            return $query;
        }

        return $query->whereRaw(self::WINDOW, [
            $from->timezone('UTC')->format('Y-m-d'),
            $to->timezone('UTC')->format('Y-m-d'),
        ]);
    }

    /**
     * @param  list<GenerationStatus>|null  $statuses
     * @return Builder<Generation>
     */
    private function filtered(User $user, ?array $statuses): Builder
    {
        return Generation::query()
            ->whereBelongsTo($user, 'user')
            ->when(
                filled($statuses),
                static fn (Builder $query): Builder => $query->whereIn('status', $statuses),
            );
    }
}
