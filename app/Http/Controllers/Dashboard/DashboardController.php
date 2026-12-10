<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PromptEdit\Finance\DataTransferObjects\CreditLedgerEntry;
use PromptEdit\Generations\DataTransferObjects\GenerationPresenter;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Support\UserGenerationQuery;

/**
 * The account at a glance: what it spent, what it got, and what is still owed an answer.
 *
 * Two windows are read rather than one. A single number tells a reader nothing about direction, and the
 * only comparison a dashboard is allowed to make is against a span of exactly the same length immediately
 * before the visible one - so `previous` is computed here from the same `totals()` call with moved bounds,
 * which is the one way to guarantee the two are the same width. The frontend is handed both sets of
 * figures and no percentage: whether a movement is worth an arrow is a display decision.
 *
 * Every number comes out of `UserGenerationQuery`, the class that already answers "what has this user
 * generated?" for the history page, so the dashboard and the history cannot describe different sets of
 * rows and a second ownership filter cannot drift away from the first. The day boundaries are that
 * class's own, shared with the spend report, so a day on this chart is the same day an operator reads.
 *
 * What is deliberately absent is provider cost and profit. Those are the site's business rather than the
 * account's, and they live on `/admin/report`; a user looking at their own dashboard has no question that
 * the margin on their fox answers. Nothing here asks Pixelforge anything either - the page is a read of
 * rows this database already holds, which is what keeps it renderable when the provider is down.
 */
class DashboardController extends Controller
{
    /**
     * The windows on offer, spelled as a query parameter arrives so the validation rule can compare
     * strings; a length nobody offered is refused rather than quietly replaced with the default, for the
     * same reason the spend report refuses a bad date - a chart of the wrong fourteen days looks exactly
     * like a chart of the right ones.
     */
    private const array RANGES = ['7', '14', '30'];

    private const int DEFAULT_RANGE = 14;

    /** Rows a gallery shows, and rows a list of movements shows. Both are layout limits, not filters. */
    private const int GALLERY = 8;

    private const int LEDGER = 5;

    public function __construct(private readonly UserGenerationQuery $generations) {}

    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        $validated = $request->validate([
            'range' => ['nullable', Rule::in(self::RANGES)],
        ]);

        $range = (int) ($validated['range'] ?? self::DEFAULT_RANGE);

        $to = CarbonImmutable::now('UTC')->startOfDay();
        $from = $to->subDays($range - 1);

        // Exactly as wide as the window above and ending the day before it begins, so the two describe
        // comparable spans. Counting back from `$from` rather than from `$to` is what makes the windows
        // adjacent: the alternative leaves a day uncounted between them.
        $previousTo = $from->subDay();
        $previousFrom = $previousTo->subDays($range - 1);

        return Inertia::render('Dashboard', [
            'range' => $range,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'activity' => $this->generations->dailyActivity($user, $from, $to),
            'window' => $this->generations->totals($user, $from, $to),
            'previous' => $this->generations->totals($user, $previousFrom, $previousTo),
            'lifetime' => $this->generations->lifetime($user),
            'recent' => self::present($this->generations->recent($user, self::GALLERY)),
            'running' => self::present($this->generations->running($user)),
            // Balance is not a prop: `HandleInertiaRequests` already shares `credits` for every page, and
            // a second copy here would be a second chance to read the wallet at a different moment.
            'ledger' => array_map(
                static fn (CreditLedgerEntry $entry): array => $entry->toArray(),
                $user->getCreditLedger()->entries(self::LEDGER),
            ),
        ]);
    }

    /**
     * Rows in the shape the history page already renders, so one presenter serves both lists.
     *
     * @param  list<Generation>  $generations
     * @return list<array<string, mixed>>
     */
    private static function present(array $generations): array
    {
        return array_map(
            static fn (Generation $generation): array => GenerationPresenter::for($generation)->toArray(),
            $generations,
        );
    }
}
