<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PromptEdit\Generations\Support\DailySpendReport;
use PromptEdit\Pixelforge\Support\Usage\UsageCheckReport;

/**
 * The operator's view of what the site spent, and what it cost to spend it.
 *
 * This controller owns exactly one decision: which UTC days a bare URL means. Everything about the
 * numbers themselves lives in `DailySpendReport`, which is also where `pixelforge:reconcile-usage` reads
 * them from, so the page and the command cannot end up describing different windows.
 *
 * The provider's side of those same days comes from `UsageCheckReport`, which reads what the reconcile
 * run kept. Nothing here asks Pixelforge for a bill during a page render - the comparison is the
 * scheduled command's job, and this page reads its output.
 *
 * The two endpoints are validated as `Y-m-d` rather than as any date PHP can imagine, because the only
 * thing that writes them is an `<input type="date">`. A stricter rule means a value that reaches the
 * query has already been proved to name one specific day - and a report that quietly fell back to the
 * default window because it could not parse what it was sent would print a clean table for dates
 * nobody asked about.
 */
class SpendReportController extends Controller
{
    /** The window a bare `/admin/report` covers, counting today - the same span the reconcile command defaults to. */
    private const int DEFAULT_DAYS = 30;

    public function __construct(
        private readonly DailySpendReport $report,
        private readonly UsageCheckReport $usage,
    ) {}

    public function __invoke(Request $request): Response
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $to = isset($validated['to'])
            ? CarbonImmutable::parse($validated['to'], 'UTC')->startOfDay()
            : CarbonImmutable::now('UTC')->startOfDay();

        $from = isset($validated['from'])
            ? CarbonImmutable::parse($validated['from'], 'UTC')->startOfDay()
            : $to->subDays(self::DEFAULT_DAYS - 1);

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages([
                'from' => __('The from day (:from) is after the to day (:to).', [
                    'from' => $from->format('Y-m-d'),
                    'to' => $to->format('Y-m-d'),
                ]),
            ]);
        }

        return Inertia::render('admin/SpendReport', [
            'days' => $this->report->days($from, $to),
            'users' => $this->report->users($from, $to),
            'totals' => $this->report->totals($from, $to),
            // What the provider says it billed for the same days, kept by the scheduled reconcile run.
            'reconciliation' => $this->usage->for($from, $to),
            // The window comes back as props as well as inside the numbers, so the two date inputs can
            // be seeded from the page they are on instead of guessing from today.
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
        ]);
    }
}
